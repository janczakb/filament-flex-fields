<?php

declare(strict_types=1);

use Bjanczak\FilamentFlexFields\Filament\Forms\Components\FlexImageUpload;
use Bjanczak\FilamentFlexFields\Support\FileUpload\Presentation\AvatarPlaceholder;
use Bjanczak\FilamentFlexFields\Tests\Support\TestableTranslatableForm;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

it('renders the custom placeholder without creating file state or storing it on submit', function (): void {
    Storage::fake('public');
    TestableTranslatableForm::$formSchema = [
        FlexImageUpload::make('avatar')->avatar()->disk('public')
            ->defaultAvatar(new AvatarPlaceholder('/images/company.png', 'Company logo', 'contain')),
    ];
    $livewire = Livewire::test(TestableTranslatableForm::class)->call('fillPlaygroundState', ['avatar' => null]);
    expect($livewire->html(false))->toContain('src="/images/company.png"', 'alt="Company logo"', 'object-fit: contain')
        ->and($livewire->instance()->getSchema('form')->getState()['avatar'])->toBeNull()
        ->and(Storage::disk('public')->allFiles())->toBe([]);
});

it('retains a real upload and returns to an empty value after removal with a placeholder configured', function (): void {
    Storage::fake('public');
    Storage::disk('public')->put('avatar.png', UploadedFile::fake()->image('avatar.png')->getContent());
    TestableTranslatableForm::$formSchema = [
        FlexImageUpload::make('avatar')->avatar()->disk('public')->defaultAvatar('/images/company.png'),
    ];
    $livewire = Livewire::test(TestableTranslatableForm::class)->call('fillPlaygroundState', ['avatar' => 'avatar.png']);
    expect($livewire->instance()->getSchema('form')->getState()['avatar'])->toBe('avatar.png');
    $livewire->call('fillPlaygroundState', ['avatar' => null]);
    expect($livewire->instance()->getSchema('form')->getState()['avatar'])->toBeNull()
        ->and($livewire->html(false))->toContain('src="/images/company.png"');
});
