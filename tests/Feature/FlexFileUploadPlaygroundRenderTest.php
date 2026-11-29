<?php

declare(strict_types=1);

use Bjanczak\FilamentFlexFields\Filament\Forms\Components\FlexFileUpload;
use Bjanczak\FilamentFlexFields\Filament\Forms\Components\FlexImageUpload;
use Bjanczak\FilamentFlexFields\Support\Playground\FlexFileUploadPlayground;
use Bjanczak\FilamentFlexFields\Support\Rendering\ControlConfigurationDictionary;
use Bjanczak\FilamentFlexFields\Tests\Support\TestableTranslatableForm;
use Filament\Forms\Components\Checkbox;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Facades\FilamentAsset;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

it('renders a balanced html tree for the file upload playground section', function () {
    TestableTranslatableForm::$formSchema = app(FlexFileUploadPlayground::class)->components();

    $html = Livewire::test(TestableTranslatableForm::class)->html(false);

    expect(substr_count($html, '<div'))
        ->toBe(substr_count($html, '</div>'))
        ->and($html)->toContain('Avatar · small', 'Attachment grid')
        ->and($html)->not->toContain('Asset injector — skeleton demo', 'Open skeleton demo', 'Quick modal CSS test', 'FffSkeletonDemo');
});

it('transports repeated upload templates once while retaining independent fields and variant limits', function (): void {
    TestableTranslatableForm::$formSchema = array_map(
        fn (int $index) => FlexFileUpload::make('attachment_'.$index)->maxSize($index === 11 ? 1024 : 5120),
        range(0, 11),
    );
    $html = Livewire::test(TestableTranslatableForm::class)->html(false);
    $document = new DOMDocument;
    $previous = libxml_use_internal_errors(true);
    try {
        $document->loadHTML($html);
        $xpath = new DOMXPath($document);
        $definitions = [];
        foreach ($xpath->query('//template[@data-fff-control-configuration-definition]') as $node) {
            $value = json_decode($node->textContent, true, flags: JSON_THROW_ON_ERROR);
            $definitions[$node->getAttribute('data-fff-control-configuration-definition')] = $value;
        }
        expect(array_count_values(array_column($definitions, 'component'))['upload-row'])->toBe(1);
        $owners = $xpath->query('//div[@data-fff-upload-config]');
        expect($owners->length)->toBe(12);
        $paths = [];
        foreach ($owners as $index => $owner) {
            $configuration = json_decode($owner->getAttribute('data-fff-upload-config'), true, flags: JSON_THROW_ON_ERROR);
            $paths[] = $configuration['statePath'];
            $options = $definitions[$configuration['renderConfigurationId']]['options'];
            expect($options)->not->toHaveKeys(['statePath', 'schemaComponentKey', 'initialFiles', 'webcamModalId'])
                ->and($configuration['initialFiles'])->toBe([])
                ->and($options['maxBytes'])->toBe(($index === 11 ? 1024 : 5120) * 1024);
        }
        expect(array_unique($paths))->toHaveCount(12);
        $rows = $xpath->query('//div[@data-fff-upload-row]/template');
        expect($rows->length)->toBe(12);
        foreach ($rows as $row) {
            expect(trim($row->textContent))->toBe('');
        }
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
});

it('preserves application row composers instead of caching or referencing their markup', function (): void {
    $composed = 0;
    view()->composer('filament-flex-fields::forms.components.file-upload.row', function () use (&$composed): void {
        $composed++;
    });
    TestableTranslatableForm::$formSchema = [FlexFileUpload::make('first'), FlexFileUpload::make('second')];
    $html = Livewire::test(TestableTranslatableForm::class)->html(false);
    expect($composed)->toBe(2)
        ->and($html)->toContain('x-for="file in files"', 'fff-flex-file-upload__card');
    expect(collect(app(ControlConfigurationDictionary::class)->all())
        ->contains(fn ($definition): bool => $definition->component === 'upload-row'))->toBeFalse();
});

it('keeps retry cancellation and removal in one stable terminal action slot without mobile row remapping', function (): void {
    TestableTranslatableForm::$formSchema = [
        FlexImageUpload::make('images')->multiple()->imageEditor()->pausable()->reorderable(),
    ];
    $html = Livewire::test(TestableTranslatableForm::class)->html(false);
    $definitions = app(ControlConfigurationDictionary::class)->all();
    $row = collect($definitions)->first(fn ($definition): bool => $definition->component === 'upload-row');
    expect($row)->not->toBeNull();
    $markup = $row->options['html'];
    $document = new DOMDocument;
    $previous = libxml_use_internal_errors(true);
    try {
        $document->loadHTML($markup);
        $xpath = new DOMXPath($document);
        $terminal = [];
        foreach (['retry', 'cancel', 'remove'] as $action) {
            $button = $xpath->query('//*[@*[name()="x-on:click" and contains(., "\''.$action.'\'")]]')->item(0);
            expect($button)->not->toBeNull();
            $terminal[] = $button->getAttribute('style');
        }
        expect(array_unique($terminal))->toHaveCount(1)
            ->and($markup)->not->toContain('--fff-action-mobile-row', '--fff-action-mobile-column')
            ->and($html)->not->toContain('--fff-action-mobile-rows');
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
});

it('renders every avatar before Alpine without a conditional mount template', function (): void {
    TestableTranslatableForm::$formSchema = app(FlexFileUploadPlayground::class)->components();
    $html = Livewire::test(TestableTranslatableForm::class)->html(false);
    $document = new DOMDocument;
    $previous = libxml_use_internal_errors(true);
    try {
        $document->loadHTML($html);
        $xpath = new DOMXPath($document);
        $avatars = $xpath->query('//div[contains(@class, "fff-flex-file-upload__avatar-shell")]');
        expect($avatars)->not->toBeFalse()->and($avatars->length)->toBe(3);
        foreach ($avatars as $avatar) {
            expect($xpath->query('ancestor::template', $avatar)->length)->toBe(0)
                ->and($avatar->hasAttribute('x-cloak'))->toBeFalse()
                ->and($xpath->query('.//button[contains(@class, "fff-flex-file-upload__avatar-fallback")]', $avatar)->length)->toBe(1)
                ->and($xpath->query('.//svg[contains(@class, "fff-flex-file-upload__avatar-ring")]/circle', $avatar)->length)->toBe(2);
            expect($xpath->query('ancestor::div[span[@data-fff-asset-batch and @data-fff-assets-ready]]', $avatar)->length)->toBeGreaterThan(0);
        }
        $galleryButtons = $xpath->query('//button[@*[name()="x-on:click" and .="openAvatarGallery()"]]');
        expect($galleryButtons->length)->toBe(2);
        foreach ($galleryButtons as $button) {
            expect($button->hasAttribute('x-cloak'))->toBeFalse();
        }
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
});

it('renders authorized grid attachments with filenames before browser initialization', function (): void {
    Storage::fake('local');
    Storage::disk('local')->put('documents/payroll.pdf', '%PDF-1.4 test');
    TestableTranslatableForm::$formSchema = [
        FlexFileUpload::make('attachments')
            ->disk('local')->multiple()->uploadLayout('grid')->default(['documents/payroll.pdf']),
    ];
    $html = Livewire::test(TestableTranslatableForm::class)
        ->call('fillPlaygroundState', ['attachments' => ['documents/payroll.pdf']])->html(false);
    expect($html)->toContain('fff-flex-file-upload__tile-face', 'payroll.pdf')
        ->and(substr_count($html, '<div'))->toBe(substr_count($html, '</div>'));
    expect(collect(app(ControlConfigurationDictionary::class)->all())
        ->contains(fn ($definition): bool => $definition->component === 'upload-row' && str_contains($definition->options['html'], 'pathLength="100"')))->toBeTrue();
});

it('clears only transient errors owned by this upload field and preserves other validation', function (): void {
    TestableTranslatableForm::$formSchema = [FlexFileUpload::make('attachments')->multiple()];
    $form = Livewire::test(TestableTranslatableForm::class);
    $component = $form->instance();
    $component->setErrorBag([
        'data.attachments.55fe6fd4-0139-4569-bc3b-e7d9a21c9035' => 'Transfer failed',
        'data.attachments' => 'At least one file is required',
        'data.attachments.metadata' => 'Invalid metadata',
        'data.other.55fe6fd4-0139-4569-bc3b-e7d9a21c9035' => 'Other transfer failed',
    ]);
    $field = $component->getSchema('form')->getComponent('attachments');
    $component->callSchemaComponentMethod($field->getKey(), 'clearTemporaryUploadErrors', []);
    expect(array_keys($component->getErrorBag()->getMessages()))->toBe([
        'data.attachments', 'data.attachments.metadata', 'data.other.55fe6fd4-0139-4569-bc3b-e7d9a21c9035',
    ]);
});

it('keeps upload readiness local and gives retained presentation factories a stable morph identity', function (): void {
    TestableTranslatableForm::$formSchema = [FlexFileUpload::make('attachments')->multiple()->uploadLayout('grid')];
    $form = Livewire::test(TestableTranslatableForm::class);
    $keys = [];
    foreach ([$form->html(false), $form->call('fillPlaygroundState', [])->html(false)] as $html) {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML($html);
            $xpath = new DOMXPath($document);
            $presentation = $xpath->query('//div[contains(@class, "fff-flex-file-upload--grid") and @x-data]')->item(0);
            expect($presentation)->not->toBeNull();
            expect($xpath->query('ancestor::*[@data-fff-local-paint]', $presentation)->length)->toBe(1);
            $keys[] = $presentation->getAttribute('wire:key');
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
    expect($keys[0])->not->toBe('')->toEndWith('.presentation')->and($keys[1])->toBe($keys[0]);
});

it('keeps inactive tab CSS and Livewire update readiness under the browser gate', function (): void {
    TestableTranslatableForm::$formSchema = [
        Tabs::make('sources')->tabs([
            Tab::make('Active')->schema([
                FlexImageUpload::make('active_avatar')->avatar()->label('Active avatar'),
            ]),
            Tab::make('Inactive')->schema([
                FlexImageUpload::make('inactive_avatar')->avatar()->label('Inactive avatar'),
            ]),
        ]),
    ];
    $form = Livewire::test(TestableTranslatableForm::class);
    $document = new DOMDocument;
    $previous = libxml_use_internal_errors(true);
    try {
        $document->loadHTML($form->html(false));
        $xpath = new DOMXPath($document);
        foreach (['Active avatar' => true, 'Inactive avatar' => false] as $label => $ready) {
            $avatar = $xpath->query('//div[@aria-label="'.$label.'" and contains(@class, "fff-flex-file-upload__avatar")]')->item(0);
            expect($avatar)->not->toBeNull();
            expect($xpath->query('ancestor::div[span[@data-fff-asset-batch and @data-fff-assets-ready]]', $avatar)->length > 0)->toBe($ready);
        }
        $document->loadHTML($form->call('fillPlaygroundState', [])->html(false));
        $xpath = new DOMXPath($document);
        expect($xpath->query('//span[@data-fff-asset-batch and @data-fff-assets-ready]')->length)->toBe(0);
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
});

it('retains the presentation owner when files change but replaces it when disabled configuration changes', function (): void {
    Storage::fake('local');
    Storage::disk('local')->put('first.pdf', '%PDF-1.4 first');
    Storage::disk('local')->put('second.pdf', '%PDF-1.4 second');
    TestableTranslatableForm::$formSchema = [
        Checkbox::make('locked'),
        FlexFileUpload::make('attachments')->disk('local')->multiple()->uploadLayout('grid')
            ->disabled(fn (Get $get): bool => (bool) $get('locked')),
    ];
    $form = Livewire::test(TestableTranslatableForm::class);
    $snapshots = [];
    $previous = libxml_use_internal_errors(true);
    try {
        foreach ([['first.pdf', false], ['second.pdf', false], ['second.pdf', true]] as [$file, $disabled]) {
            $document = new DOMDocument;
            $document->loadHTML($form->call('fillPlaygroundState', ['attachments' => [$file], 'locked' => $disabled])->html(false));
            $xpath = new DOMXPath($document);
            $owner = $xpath->query('//div[contains(@class, "fff-flex-file-upload--grid") and @x-data]')->item(0);
            $configuration = json_decode($owner->getAttribute('data-fff-upload-config'), true, flags: JSON_THROW_ON_ERROR);
            if (isset($configuration['renderConfigurationId'])) {
                $definition = $xpath->query('//template[@data-fff-control-configuration-definition="'.$configuration['renderConfigurationId'].'"]')->item(0);
                expect($definition)->not->toBeNull();
                $configuration = [...json_decode($definition->textContent, true, flags: JSON_THROW_ON_ERROR)['options'], ...$configuration];
            }
            $snapshots[] = [
                'key' => $owner->getAttribute('wire:key'),
                'factory' => $owner->getAttribute('x-data'),
                'config' => $configuration,
            ];
            expect($xpath->query('.//div[contains(@class, "fff-flex-file-upload__files") and @*[name()="wire:ignore"]]', $owner)->length)->toBe(1);
        }
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
    expect($snapshots[0]['key'])->toBe($snapshots[1]['key'])
        ->and($snapshots[0]['factory'])->toBe($snapshots[1]['factory'])
        ->and($snapshots[0]['config']['initialFiles'][0]['name'])->toBe('first.pdf')
        ->and($snapshots[1]['config']['initialFiles'][0]['name'])->toBe('second.pdf')
        ->and($snapshots[2]['key'])->not->toBe($snapshots[1]['key'])
        ->and($snapshots[2]['config']['isDisabled'])->toBeTrue();
});

/** Resolve the public field markup and its fragment-local configuration dictionary. */
function flexUploadTransportSnapshot(string $html, string $statePath): array
{
    $document = new DOMDocument;
    $previous = libxml_use_internal_errors(true);
    try {
        $document->loadHTML($html);
        $xpath = new DOMXPath($document);
        foreach ($xpath->query('//div[@data-fff-native-upload-config]') as $transport) {
            $configuration = json_decode($transport->getAttribute('data-fff-native-upload-config'), true, flags: JSON_THROW_ON_ERROR);
            if (($configuration['statePath'] ?? null) !== $statePath) {
                continue;
            }
            if (isset($configuration['renderConfigurationId'])) {
                $definition = $xpath->query('//template[@data-fff-control-configuration-definition="'.$configuration['renderConfigurationId'].'"]')->item(0);
                expect($definition)->not->toBeNull();
                $configuration = [...json_decode($definition->textContent, true, flags: JSON_THROW_ON_ERROR)['options'], ...$configuration];
            }

            return ['key' => $transport->getAttribute('wire:key'), 'configuration' => $configuration,
                'html' => $document->saveHTML($transport)];
        }
        throw new RuntimeException('Missing upload transport for '.$statePath);
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
}

it('renders owned transports for normal editor and legacy aliases without the Filament FilePond asset URL', function (): void {
    TestableTranslatableForm::$formSchema = [
        FlexFileUpload::make('plain'),
        FlexFileUpload::make('legacy')->uploadTransport('native'),
        FlexImageUpload::make('edited')->imageEditor()->imageCropAspectRatio('1:1')->imageResizeTargetWidth('800'),
    ];
    $html = Livewire::test(TestableTranslatableForm::class)->html(false);
    $nativeUrl = FilamentAsset::getAlpineComponentSrc('file-upload', 'filament/forms');
    expect($nativeUrl)->toBeString()->not->toBe('');
    foreach (['plain', 'legacy', 'edited'] as $field) {
        $snapshot = flexUploadTransportSnapshot($html, 'data.'.$field);
        expect($snapshot['configuration']['transport'])->toBe('livewire')
            ->and($snapshot['configuration'])->not->toHaveKey('nativeComponentSrc')
            ->and(html_entity_decode($snapshot['html']))->not->toContain($nativeUrl, 'fileUploadFormComponent(');
    }
    expect(flexUploadTransportSnapshot($html, 'data.edited')['configuration'])
        ->toMatchArray(['hasImageEditor' => true, 'automaticallyCropImagesAspectRatio' => '1:1', 'automaticallyResizeImagesWidth' => '800']);
});

it('replaces only the affected transport when reactive MIME minimum-size and crop settings change', function (): void {
    TestableTranslatableForm::$formSchema = [
        Checkbox::make('different_mime'),
        Checkbox::make('different_minimum'),
        Checkbox::make('different_crop'),
        FlexImageUpload::make('dynamic')
            ->acceptedFileTypes(fn (Get $get): array => $get('different_mime') ? ['image/jpeg'] : ['image/png'])
            ->minSize(fn (Get $get): int => $get('different_minimum') ? 2 : 1)
            ->imageCropAspectRatio(fn (Get $get): string => $get('different_crop') ? '16:9' : '1:1'),
        FlexImageUpload::make('unchanged')->acceptedFileTypes(['image/webp'])->minSize(3)->imageCropAspectRatio('4:3'),
    ];
    $form = Livewire::test(TestableTranslatableForm::class);
    $snapshots = [];
    $untouched = [];
    foreach ([[false, false, false], [true, false, false], [false, true, false], [false, false, true]] as [$mime, $minimum, $crop]) {
        $html = $form->call('fillPlaygroundState', ['different_mime' => $mime, 'different_minimum' => $minimum, 'different_crop' => $crop])->html(false);
        $snapshots[] = flexUploadTransportSnapshot($html, 'data.dynamic');
        $untouched[] = flexUploadTransportSnapshot($html, 'data.unchanged');
    }
    expect(array_unique(array_column($snapshots, 'key')))->toHaveCount(4)
        ->and(array_unique(array_column($untouched, 'key')))->toHaveCount(1);
    expect($snapshots[0]['configuration'])->toMatchArray(['acceptedFileTypes' => ['image/png'], 'minSize' => '1KB', 'automaticallyCropImagesAspectRatio' => '1:1'])
        ->and($snapshots[1]['configuration']['acceptedFileTypes'])->toBe(['image/jpeg'])
        ->and($snapshots[2]['configuration']['minSize'])->toBe('2KB')
        ->and($snapshots[3]['configuration']['automaticallyCropImagesAspectRatio'])->toBe('16:9');
    foreach ($untouched as $snapshot) {
        expect($snapshot['configuration'])->toMatchArray(['acceptedFileTypes' => ['image/webp'], 'minSize' => '3KB', 'automaticallyCropImagesAspectRatio' => '4:3']);
    }
});

it('keeps transport identity stable when only the hydrated file index changes', function (): void {
    Storage::fake('local');
    Storage::disk('local')->put('first.pdf', '%PDF-1.4 first');
    Storage::disk('local')->put('second.pdf', '%PDF-1.4 second');
    TestableTranslatableForm::$formSchema = [FlexFileUpload::make('attachments')->disk('local')->multiple()];
    $form = Livewire::test(TestableTranslatableForm::class);
    $first = flexUploadTransportSnapshot($form->call('fillPlaygroundState', ['attachments' => ['first.pdf']])->html(false), 'data.attachments');
    $second = flexUploadTransportSnapshot($form->call('fillPlaygroundState', ['attachments' => ['second.pdf']])->html(false), 'data.attachments');
    expect($first['key'])->not->toBe('')->toBe($second['key'])
        ->and(array_column(array_filter($first['configuration']['initialIndex']), 'name'))->toBe(['first.pdf'])
        ->and(array_column(array_filter($second['configuration']['initialIndex']), 'name'))->toBe(['second.pdf']);
});
