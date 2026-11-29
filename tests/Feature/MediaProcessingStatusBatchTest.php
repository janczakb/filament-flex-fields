<?php

declare(strict_types=1);

use Bjanczak\FilamentFlexFields\Filament\Forms\Components\FlexFileUpload;
use Bjanczak\FilamentFlexFields\Support\FileUpload\Media\Processing\ProcessingStatusBatch;
use Bjanczak\FilamentFlexFields\Tests\Support\TestableTranslatableForm;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Support\Components\Attributes\ExposedLivewireMethod;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Renderless;
use Livewire\Livewire;

class ProcessingStatusTestUpload extends FlexFileUpload
{
    public static array $responses = [];

    public static array $reads = [];

    public function getMediaProcessingFiles(): array
    {
        self::$reads[] = $this->getName();
        $result = self::$responses[$this->getName()] ?? [];
        if ($result instanceof Throwable) {
            throw $result;
        }

        return $result;
    }
}

beforeEach(function (): void {
    ProcessingStatusTestUpload::$responses = [];
    ProcessingStatusTestUpload::$reads = [];
});

it('resolves only visible native schema fields and keeps every field file authorization', function (): void {
    Storage::fake('public');
    Storage::disk('public')->put('first.txt', 'first');
    Storage::disk('public')->put('second.txt', 'second');
    TestableTranslatableForm::$formSchema = [
        FlexFileUpload::make('first')->disk('public'),
        FlexFileUpload::make('second')->disk('public'),
        ProcessingStatusTestUpload::make('hidden')->hidden(),
        FileUpload::make('native')->disk('public'),
        TextInput::make('text'),
    ];
    $component = Livewire::test(TestableTranslatableForm::class)
        ->call('fillPlaygroundState', ['first' => 'first.txt', 'second' => 'second.txt'])->instance();
    $result = app(ProcessingStatusBatch::class)->read($component, ['form.first', 'form.second', 'form.hidden', 'form.native', 'form.text', 'form.absent']);
    expect($result['form.first']['error'])->toBeNull()
        ->and(array_column($result['form.first']['files'], 'name'))->toBe(['first.txt'])
        ->and(array_column($result['form.second']['files'], 'name'))->toBe(['second.txt'])
        ->and(ProcessingStatusTestUpload::$reads)->toBe([]);
    foreach (['form.hidden', 'form.native', 'form.text', 'form.absent'] as $key) {
        expect($result[$key])->toBe(['files' => null, 'error' => 'unavailable']);
    }
});

it('isolates failed authorization without exposing exception details or blocking another field', function (): void {
    TestableTranslatableForm::$formSchema = [ProcessingStatusTestUpload::make('denied'), ProcessingStatusTestUpload::make('allowed')];
    $component = Livewire::test(TestableTranslatableForm::class)->instance();
    ProcessingStatusTestUpload::$responses = [
        'denied' => new RuntimeException('secret disk path and tenant data'),
        'allowed' => ['owned' => ['name' => 'photo.jpg', 'processingStatus' => 'ready']],
    ];
    $result = app(ProcessingStatusBatch::class)->read($component, ['form.denied', 'form.allowed', 'form.allowed']);
    expect($result['form.denied'])->toBe(['files' => null, 'error' => 'unavailable'])
        ->and($result['form.allowed']['files']['owned']['processingStatus'])->toBe('ready')
        ->and(json_encode($result))->not->toContain('secret')
        ->and(ProcessingStatusTestUpload::$reads)->toBe(['denied', 'allowed']);
});

it('rejects invalid and oversized batches before reading any field', function (): void {
    TestableTranslatableForm::$formSchema = [ProcessingStatusTestUpload::make('allowed')];
    $component = Livewire::test(TestableTranslatableForm::class)->instance();
    foreach ([array_fill(0, 101, 'form.allowed'), ['form.allowed', null], ['form.allowed', "form.\ninvalid"], [str_repeat('x', 2049)]] as $keys) {
        expect(fn () => app(ProcessingStatusBatch::class)->read($component, $keys))->toThrow(InvalidArgumentException::class);
    }
    expect(ProcessingStatusTestUpload::$reads)->toBe([])
        ->and(app(ProcessingStatusBatch::class)->read($component, []))->toBe([]);
});

it('returns an explicit field budget error instead of silently truncating conversion status', function (): void {
    TestableTranslatableForm::$formSchema = [ProcessingStatusTestUpload::make('count'), ProcessingStatusTestUpload::make('bytes'), ProcessingStatusTestUpload::make('small')];
    $component = Livewire::test(TestableTranslatableForm::class)->instance();
    ProcessingStatusTestUpload::$responses = [
        'count' => array_fill(0, 1001, ['processingStatus' => 'ready']),
        'bytes' => ['large' => ['name' => str_repeat('x', ProcessingStatusBatch::MAX_RESPONSE_BYTES)]],
        'small' => ['owned' => ['processingStatus' => 'processing']],
    ];
    $result = app(ProcessingStatusBatch::class)->read($component, ['form.count', 'form.bytes', 'form.small']);
    expect($result['form.count'])->toBe(['files' => null, 'error' => 'status_budget_exceeded'])
        ->and($result['form.bytes'])->toBe(['files' => null, 'error' => 'status_budget_exceeded'])
        ->and($result['form.small']['files']['owned']['processingStatus'])->toBe('processing')
        ->and(strlen(json_encode($result)))->toBeLessThan(ProcessingStatusBatch::MAX_RESPONSE_BYTES);
});

it('enforces a total response budget across otherwise valid fields', function (): void {
    TestableTranslatableForm::$formSchema = [ProcessingStatusTestUpload::make('first'), ProcessingStatusTestUpload::make('second'), ProcessingStatusTestUpload::make('third')];
    $component = Livewire::test(TestableTranslatableForm::class)->instance();
    ProcessingStatusTestUpload::$responses = [
        'first' => ['one' => ['name' => str_repeat('x', 600000)]],
        'second' => ['two' => ['name' => str_repeat('x', 600000)]],
        'third' => ['small' => ['processingStatus' => 'ready']],
    ];
    $result = app(ProcessingStatusBatch::class)->read($component, ['form.first', 'form.second', 'form.third']);
    expect($result['form.first']['error'])->toBeNull()
        ->and($result['form.second']['error'])->toBe('status_budget_exceeded')
        ->and($result['form.third']['error'])->toBeNull()
        ->and(strlen(json_encode($result)))->toBeLessThan(ProcessingStatusBatch::MAX_RESPONSE_BYTES);
});

it('exposes the batch through the native renderless schema dispatcher', function (): void {
    TestableTranslatableForm::$formSchema = [FlexFileUpload::make('anchor'), ProcessingStatusTestUpload::make('target')];
    $component = Livewire::test(TestableTranslatableForm::class)->instance();
    ProcessingStatusTestUpload::$responses = ['target' => ['owned' => ['processingStatus' => 'ready']]];
    $result = $component->callSchemaComponentMethod('form.anchor', 'getMediaProcessingBatch', ['componentKeys' => ['form.target']]);
    expect($result['form.target']['files']['owned']['processingStatus'])->toBe('ready');
    $method = new ReflectionMethod(FlexFileUpload::class, 'getMediaProcessingBatch');
    expect($method->getAttributes(ExposedLivewireMethod::class))->toHaveCount(1)
        ->and($method->getAttributes(Renderless::class))->toHaveCount(1);
});
