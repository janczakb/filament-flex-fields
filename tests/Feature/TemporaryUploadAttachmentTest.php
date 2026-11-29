<?php

declare(strict_types=1);

use Bjanczak\FilamentFlexFields\Filament\Forms\Components\FlexFileUpload;
use Bjanczak\FilamentFlexFields\Support\FileUpload\Media\UploadAdmission;
use Bjanczak\FilamentFlexFields\Support\FileUpload\Media\Uploads\TemporaryUploadAttachment;
use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaFailure;
use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaWrite;
use Bjanczak\FilamentFlexFields\Support\Media\MediaOs;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\DatabaseUploadSessionRepository;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\LocalResumableUploads;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\LocalUploadOptions;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\UploadScope;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\UploadSessionSchema;
use Bjanczak\FilamentFlexFields\Tests\Support\TestableTranslatableForm;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->root = sys_get_temp_dir().'/fff-attachment-test-'.Str::uuid();
    UploadSessionSchema::create(DB::connection()->getSchemaBuilder());
    $this->repo = new DatabaseUploadSessionRepository(DB::connection());
    $this->scope = new UploadScope('user:1', 'tenant:1', 'gallery', 'draft:1');
    $this->uploads = new LocalResumableUploads($this->repo, app(MediaOs::class), new LocalUploadOptions($this->root));
    $this->bridge = new TemporaryUploadAttachment($this->repo, $this->uploads);
    $this->session = $this->uploads->create($this->scope, 'brief.txt', 12);
    $input = fopen('php://temp', 'w+b');
    fwrite($input, 'hello world!');
    rewind($input);
    try {
        $this->uploads->append($this->scope, $this->session->id, 0, $input, 12);
        $this->uploads->complete($this->scope, $this->session->id, new MediaWrite);
    } finally {
        fclose($input);
    }
});

afterEach(function (): void {
    $binding = $this->repo->find($this->scope, $this->session->id)->metadata['temporary'] ?? null;
    if (is_array($binding)) {
        $path = FileUploadConfiguration::path($binding['filename']);
        FileUploadConfiguration::storage()->delete([$path, $path.'.json']);
    }
    foreach (glob($this->root.'/*') ?: [] as $path) {
        unlink($path);
    }
    if (is_dir($this->root)) {
        rmdir($this->root);
    }
});

it('attaches a verified stream once without a permanent receipt or a browser re-upload', function (): void {
    $first = $this->bridge->stage($this->scope, $this->session->id);
    $again = $this->bridge->stage($this->scope, $this->session->id);
    expect($first['fileKey'])->toBe($again['fileKey'])
        ->and($first['file']->getFilename())->toBe($again['file']->getFilename())
        ->and($first['file']->getClientOriginalName())->toBe('brief.txt')
        ->and($first['file']->getSize())->toBe(12)
        ->and($this->repo->find($this->scope, $this->session->id)->status)->toBe('staged')
        ->and($this->repo->find($this->scope, $this->session->id)->receipt)->toBeNull();
    $stream = $first['file']->readStream();
    expect(stream_get_contents($stream))->toBe('hello world!');
    fclose($stream);
    expect(glob($this->root.'/*'))->toHaveCount(1);
});

it('recovers an interrupted or corrupted temporary copy using the same reserved identity', function (): void {
    $first = $this->bridge->stage($this->scope, $this->session->id);
    $path = FileUploadConfiguration::path($first['file']->getFilename());
    FileUploadConfiguration::storage()->put($path, 'wrong bytes!');
    FileUploadConfiguration::storage()->delete($path.'.json');
    $again = $this->bridge->stage($this->scope, $this->session->id);
    expect($again['fileKey'])->toBe($first['fileKey'])
        ->and(FileUploadConfiguration::storage()->get($path))->toBe('hello world!')
        ->and($again['file']->getClientOriginalName())->toBe('brief.txt');
});

it('rejects another draft and cancelled sessions before attaching temporary data', function (): void {
    expect(fn () => $this->bridge->stage(new UploadScope('user:1', 'tenant:1', 'gallery', 'other'), $this->session->id))->toThrow(MediaFailure::class);
    expect($this->repo->find($this->scope, $this->session->id)->metadata)->not->toHaveKey('temporary');
    $this->uploads->abort($this->scope, $this->session->id);
    expect(fn () => $this->bridge->stage($this->scope, $this->session->id))->toThrow(MediaFailure::class);
});

it('uses ordinary field admission and persistence after a staged attachment', function (): void {
    Storage::fake('public');
    TestableTranslatableForm::$formSchema = [FlexFileUpload::make('attachment')->uploadTransport('livewire')->disk('public')->directory('from-session')->acceptedFileTypes(['text/plain'])];
    $form = Livewire::test(TestableTranslatableForm::class)->instance()->getSchema('form');
    $field = $form->getComponent('attachment');
    $attachment = $this->bridge->stage($this->scope, $this->session->id);
    app(UploadAdmission::class)->validate($field, $attachment['file']);
    $field->state([$attachment['fileKey'] => $attachment['file']]);
    $state = $form->getState();
    expect($state['attachment'])->toBeString()->toStartWith('from-session/');
    Storage::disk('public')->assertExists($state['attachment']);
    expect(Storage::disk('public')->get($state['attachment']))->toBe('hello world!');
});
