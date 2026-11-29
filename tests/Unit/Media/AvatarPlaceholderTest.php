<?php

declare(strict_types=1);

use Bjanczak\FilamentFlexFields\Filament\Forms\Components\FlexImageUpload;
use Bjanczak\FilamentFlexFields\Filament\Forms\Components\Spatie\FlexSpatieMediaLibraryFileUpload;
use Bjanczak\FilamentFlexFields\Support\FileUpload\Presentation\AvatarPlaceholder;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;

it('supports application owned URLs and presentation options independently per avatar', function (): void {
    $placeholder = new AvatarPlaceholder('/images/profile.svg', 'Company avatar', 'contain', 'same-origin');
    expect(FlexImageUpload::make('avatar')->avatar()->defaultAvatar($placeholder)->getDefaultAvatar())->toBe($placeholder)
        ->and(FlexImageUpload::make('other')->avatar()->getDefaultAvatar())->toBeNull();
});

it('resolves a custom avatar provider dynamically without changing file defaults', function (): void {
    $url = '/images/first.png';
    $field = FlexImageUpload::make('avatar')->avatar()->defaultAvatarUsing(function () use (&$url): string {
        return $url;
    });
    expect($field->getDefaultAvatar()?->url)->toBe('/images/first.png')
        ->and($field->getDefaultState())->toBeNull();
    $url = 'https://www.gravatar.com/avatar/'.hash('sha256', 'person@example.com').'?s=256&d=identicon';
    expect($field->getDefaultAvatar()?->url)->toBe($url)
        ->and($field->getDefaultState())->toBeNull();
});

it('does not call providers for disabled placeholders or ordinary uploads', function (): void {
    $provider = fn () => throw new RuntimeException('Provider should not be called');
    expect(FlexImageUpload::make('photo')->defaultAvatarUsing($provider)->getDefaultAvatar())->toBeNull()
        ->and(FlexImageUpload::make('avatar')->avatar()->defaultAvatarUsing($provider)->defaultAvatarEnabled(false)->getDefaultAvatar())->toBeNull();
});

it('recovers from provider failures through an application fallback', function (): void {
    $failure = new RuntimeException('Unavailable avatar provider');
    $field = FlexImageUpload::make('avatar')->avatar()
        ->defaultAvatarUsing(fn () => throw $failure)
        ->defaultAvatarFallbackUsing(function (Throwable $error) use ($failure): string {
            expect($error)->toBe($failure);

            return '/images/fallback.png';
        });
    expect($field->getDefaultAvatar()?->url)->toBe('/images/fallback.png');
    $field->defaultAvatarFallbackUsing(fn () => throw new RuntimeException('Fallback unavailable'));
    expect($field->getDefaultAvatar())->toBeNull();
});

it('supports the same display only placeholder on the Spatie adapter', function (): void {
    $field = FlexSpatieMediaLibraryFileUpload::make('avatar')->avatar()->defaultAvatar('/images/spatie-default.png');
    expect($field->getDefaultAvatar()?->url)->toBe('/images/spatie-default.png')
        ->and($field->getDefaultState())->toBeNull();
})->skip(! class_exists(SpatieMediaLibraryFileUpload::class));

it('rejects executable or ambiguous placeholder URLs', function (string $url): void {
    expect(fn () => new AvatarPlaceholder($url))->toThrow(InvalidArgumentException::class);
})->with(['javascript:alert(1)', 'data:image/svg+xml,test', '//example.com/avatar.png', "https://example.com/a\n.png", '']);
