<?php

declare(strict_types=1);

use Bjanczak\FilamentFlexFields\Filament\Forms\Components\FlexImageUpload;
use Bjanczak\FilamentFlexFields\Filament\Forms\Components\Spatie\FlexSpatieMediaLibraryFileUpload;
use Bjanczak\FilamentFlexFields\Support\FileUpload\Avatar\AvatarCollection;
use Bjanczak\FilamentFlexFields\Support\FileUpload\Avatar\AvatarGallery;
use Bjanczak\FilamentFlexFields\Support\FileUpload\Avatar\AvatarImage;
use Bjanczak\FilamentFlexFields\Support\FileUpload\Avatar\AvatarOption;
use Bjanczak\FilamentFlexFields\Support\FileUpload\Avatar\AvatarPage;
use Bjanczak\FilamentFlexFields\Support\FileUpload\Avatar\CallbackAvatarProvider;
use Bjanczak\FilamentFlexFields\Support\Rendering\ControlConfigurationDictionary;
use Bjanczak\FilamentFlexFields\Tests\Support\TestableTranslatableForm;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

function avatarGalleryTestField(?AvatarGallery $gallery = null): FlexImageUpload
{
    TestableTranslatableForm::$formSchema = [FlexImageUpload::make('avatar')->avatar()->avatarGallery($gallery ?? true)];

    return Livewire::test(TestableTranslatableForm::class)->instance()->getSchema('form')->getComponent('avatar');
}

it('starts without gallery resources unless explicitly enabled on an avatar', function (): void {
    expect(FlexImageUpload::make('photo')->avatarGallery()->getAvatarGallery())->toBeNull()
        ->and(FlexImageUpload::make('avatar')->avatar()->getAvatarGalleryConfiguration())->toBeNull()
        ->and(FlexImageUpload::make('avatar')->avatar()->avatarGallery(false)->getAvatarGallery())->toBeNull()
        ->and(array_column(avatarGalleryTestField()->getAvatarGalleryConfiguration()['collections'], 'id'))
        ->toBe(['flex-pack', 'flex-art', 'flex-greek', 'flex-slavic', 'flex-egypt']);
});

it('can replace all defaults with one FLEX category and select its original', function (): void {
    $field = avatarGalleryTestField(new AvatarGallery([AvatarCollection::flexPack(category: 'greek')]));
    expect(array_column($field->getAvatarGalleryConfiguration()['collections'], 'id'))->toBe(['flex-greek'])
        ->and(fn () => $field->getAvatarGalleryPage('critters'))->toThrow(ValidationException::class)
        ->and(fn () => $field->getAvatarGalleryPage('flex-pack'))->toThrow(ValidationException::class);

    $item = $field->getAvatarGalleryPage('flex-greek')['items'][0];
    expect($field->getAvatarGalleryPreviews('flex-greek', [['id' => $item['id'], 'token' => $item['token']]])[$item['id']]['url'])
        ->toEndWith('/greek/preview-300px/'.$item['id'].'.avif')
        ->and($field->getAvatarGallerySelection('flex-greek', $item['id'], $item['token'])['type'])->toBe('image/avif');
});

it('uses paginated metadata and generates only requested visible DiceBear images locally', function (): void {
    $field = avatarGalleryTestField(AvatarGallery::defaults(includeDiceBear: true));
    $page = $field->getAvatarGalleryPage('critters');
    expect($page['items'])->toHaveCount(12)
        ->and($page['nextCursor'])->toBe('12')
        ->and(json_encode($page))->not->toContain('<svg', 'base64', 'api.dicebear.com');
    $item = $page['items'][0];
    $preview = $field->getAvatarGalleryPreviews('critters', [['id' => $item['id'], 'token' => $item['token']]]);
    expect($preview)->toHaveCount(1)
        ->and($preview[0]['type'])->toBe('image/svg+xml')
        ->and(base64_decode($preview[0]['base64']))->toContain('<svg');
    $selected = $field->getAvatarGallerySelection('critters', $item['id'], $item['token']);
    expect($selected)->toBe($preview[0])
        ->and($field->getDefaultState())->toBeNull()
        ->and($field->getAvatarGalleryPage('critters', '12')['items'][0]['id'])->toBe('12');
});

it('renders all three bundled styles including locally generated Dylan attribution', function (): void {
    $field = avatarGalleryTestField(AvatarGallery::defaults(includeDiceBear: true));
    foreach (['critters', 'dylan', 'sprouts'] as $style) {
        $item = $field->getAvatarGalleryPage($style)['items'][0];
        expect(base64_decode($field->getAvatarGallerySelection($style, $item['id'], $item['token'])['base64']))->toContain('<svg');
    }
    expect($field->getAvatarGallery()->collection('dylan')->attribution)->toContain('Natalia Spivak', 'CC BY 4.0');
});

it('rejects forged selections, unknown collections and stale disabled fields', function (): void {
    $field = avatarGalleryTestField(AvatarGallery::defaults(includeDiceBear: true));
    $item = $field->getAvatarGalleryPage('critters')['items'][0];
    expect(fn () => $field->getAvatarGallerySelection('critters', '59', $item['token']))->toThrow(ValidationException::class)
        ->and(fn () => $field->getAvatarGallerySelection('sprouts', $item['id'], $item['token']))->toThrow(ValidationException::class)
        ->and(fn () => $field->getAvatarGalleryPage('not-configured'))->toThrow(ValidationException::class)
        ->and(fn () => $field->getAvatarGalleryPreviews('critters', array_fill(0, 9, ['id' => $item['id'], 'token' => $item['token']])))->toThrow(ValidationException::class);
    $field->disabled();
    expect(fn () => $field->getAvatarGallerySelection('critters', $item['id'], $item['token']))->toThrow(ValidationException::class)
        ->and(fn () => $field->getAvatarGalleryPage('critters'))->toThrow(ValidationException::class);
});

it('rechecks custom provider membership when an avatar is selected', function (): void {
    $allowed = true;
    $provider = new CallbackAvatarProvider(
        fn (?string $cursor, int $limit): AvatarPage => new AvatarPage([new AvatarOption('member', 'Member'), new AvatarOption('locked', 'Locked', true)]),
        function (string $id) use (&$allowed): ?AvatarImage {
            return $allowed && $id === 'member' ? AvatarImage::svg('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 40 40"><circle cx="20" cy="20" r="10"/></svg>') : null;
        },
    );
    $field = avatarGalleryTestField(new AvatarGallery([new AvatarCollection('team', 'Team', $provider)]));
    $page = $field->getAvatarGalleryPage('team');
    expect($page['items'][1]['token'])->toBeNull();
    $item = $page['items'][0];
    $allowed = false;
    expect(fn () => $field->getAvatarGallerySelection('team', $item['id'], $item['token']))->toThrow(ValidationException::class);
});

it('keeps disk catalogue paths private and does not overwrite a catalogue original', function (): void {
    Storage::fake('private');
    $bytes = UploadedFile::fake()->image('character.png', 64, 64)->getContent();
    Storage::disk('private')->put('originals/character.png', $bytes);
    $field = avatarGalleryTestField(new AvatarGallery([AvatarCollection::disk('photos', 'Photos', 'private', [
        'character' => ['path' => 'originals/character.png', 'label' => 'Character'],
    ])]));
    $page = $field->getAvatarGalleryPage('photos');
    expect(json_encode($page))->not->toContain('originals/', 'private');
    $selected = $field->getAvatarGallerySelection('photos', 'character', $page['items'][0]['token']);
    expect(base64_decode($selected['base64']))->toBe($bytes)
        ->and(Storage::disk('private')->get('originals/character.png'))->toBe($bytes);
});

it('exposes gallery methods through the schema broker without a page rerender', function (): void {
    TestableTranslatableForm::$formSchema = [FlexImageUpload::make('avatar')->avatar()->avatarGallery()];
    $livewire = Livewire::test(TestableTranslatableForm::class);
    $key = $livewire->instance()->getSchema('form')->getComponent('avatar')->getKey();
    $livewire->call('callSchemaComponentMethod', $key, 'getAvatarGalleryPage', ['collection' => 'flex-pack'])
        ->assertHasNoErrors();
});

it('shares gallery configuration with the optional Spatie adapter', function (): void {
    $field = FlexSpatieMediaLibraryFileUpload::make('avatar')->avatar()->avatarGallery();
    expect($field->getAvatarGallery())->toBeInstanceOf(AvatarGallery::class);
})->skip(! class_exists(SpatieMediaLibraryFileUpload::class));

it('transports one stock gallery template while keeping every closed field and its options independent', function (): void {
    TestableTranslatableForm::$formSchema = array_map(
        fn (int $index) => FlexImageUpload::make('avatar_'.$index)->avatar()->avatarGallery(), range(0, 11),
    );
    $html = Livewire::test(TestableTranslatableForm::class)->html(false);
    $document = new DOMDocument;
    $previous = libxml_use_internal_errors(true);
    try {
        $document->loadHTML($html);
        $xpath = new DOMXPath($document);
        $definitions = [];
        foreach ($xpath->query('//template[@data-fff-control-configuration-definition]') as $node) {
            $definition = json_decode($node->textContent, true, flags: JSON_THROW_ON_ERROR);
            if ($definition['component'] === 'upload-gallery') {
                $definitions[$node->getAttribute('data-fff-control-configuration-definition')] = $definition;
            }
        }
        expect($definitions)->toHaveCount(1);
        $templates = $xpath->query('//div[@data-fff-avatar-gallery]/template');
        expect($templates->length)->toBe(12);
        foreach ($templates as $template) {
            expect(trim($template->textContent))->toBe('')
                ->and($template->getAttribute('x-if'))->toBe('avatarGallery')
                ->and($definitions[$template->parentNode->getAttribute('data-fff-control-configuration-id')]['options']['html'])
                ->toContain('<div x-data="avatarGallery">', 'fff-avatar-gallery__skeleton');
        }
        expect($xpath->query('//div[@data-fff-upload-config]')->length)->toBe(12);
        $presentationIds = [];
        foreach ($xpath->query('//div[@data-fff-upload-config]') as $owner) {
            $configuration = json_decode($owner->getAttribute('data-fff-upload-config'), true, flags: JSON_THROW_ON_ERROR);
            expect($configuration)->not->toHaveKey('avatarGallery');
            $presentationIds[] = $configuration['renderConfigurationId'];
        }
        expect(array_unique($presentationIds))->toHaveCount(1);
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
});

it('renders gallery content independently when an application registers a view composer', function (): void {
    $composed = 0;
    view()->composer('filament-flex-fields::forms.components.file-upload.avatar-gallery-content', function () use (&$composed): void {
        $composed++;
    });
    TestableTranslatableForm::$formSchema = [
        FlexImageUpload::make('first')->avatar()->avatarGallery(),
        FlexImageUpload::make('second')->avatar()->avatarGallery(),
    ];
    $html = Livewire::test(TestableTranslatableForm::class)->html(false);
    expect($composed)->toBe(2)
        ->and(substr_count($html, '<div x-data="avatarGallery">'))->toBe(2);
    expect(collect(app(ControlConfigurationDictionary::class)->all())
        ->contains(fn ($definition): bool => $definition->component === 'upload-gallery'))->toBeFalse();
});

it('leaves inline cropping inert until the owning avatar receives its first valid image', function (): void {
    TestableTranslatableForm::$formSchema = [FlexImageUpload::make('avatar')->avatar()->avatarGallery()];
    $html = Livewire::test(TestableTranslatableForm::class)->html(false);
    $document = new DOMDocument;
    $previous = libxml_use_internal_errors(true);
    try {
        $document->loadHTML($html);
        $xpath = new DOMXPath($document);
        $stages = $xpath->query('//div[contains(@class, "fff-flex-file-upload__avatar-stage")]');
        expect($stages->length)->toBe(1)
            ->and($xpath->query('ancestor::template[@*[name()="x-if" and .="avatarCropMounted"]]', $stages->item(0))->length)->toBe(1)
            ->and($xpath->query('//div[contains(@class, "fff-flex-file-upload__avatar-shell")]/ancestor::template')->length)->toBe(0);
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
});
