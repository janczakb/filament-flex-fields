<?php

declare(strict_types=1);

use Bjanczak\FilamentFlexFields\Filament\Forms\Components\FlexFileUpload;
use Bjanczak\FilamentFlexFields\Support\Media\Annotations\CanvasAssets;
use Bjanczak\FilamentFlexFields\Support\Media\Annotations\ImageAnnotationTarget;
use Bjanczak\FilamentFlexFields\Tests\Support\TestableFileViewerForm;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

it('opens an owned temporary PDF in Canvas without globally enabling Livewire PDF previews', function (): void {
    $this->artisan('fff:annotations:migrate')->assertSuccessful();
    $this->actingAs(new GenericUser(['id' => 1]));
    Storage::fake('local');
    config()->set('livewire.temporary_file_upload.disk', 'local');
    $previewMimes = config('livewire.temporary_file_upload.preview_mimes');
    TestableFileViewerForm::$formSchema = [FlexFileUpload::make('files')->disk('local')
        ->imageAnnotations(fn (): ImageAnnotationTarget => new ImageAnnotationTarget('test', 'document', 'v1'))];
    $test = Livewire::test(TestableFileViewerForm::class)
        ->upload('data.files.owned', [UploadedFile::fake()->createWithContent('document.pdf', "%PDF-1.7\n%%EOF\n")]);
    request()->setLaravelSession(app('session')->driver());
    $instance = $test->instance();
    $field = $instance->getSchema('form')->getComponent('files');
    $instance->mountAction('annotateImage', ['fileKey' => 'owned'], ['schemaComponent' => $field->getKey()]);
    $schema = $instance->getSchema($instance->getMountedActionSchemaName());
    $data = $schema->getComponents()[0]->getViewData()['annotationData'];
    expect($data)->not->toHaveKey('error')
        ->and($data['mediaType'])->toBe('pdf')
        ->and($data['sdkStyleBaseUrl'])->toBe(CanvasAssets::BASE_URL)
        ->and(parse_url($data['url'], PHP_URL_PATH))->toStartWith('/filament-flex-fields/media/canvas/temporary-pdf/')
        ->and($data['url'])->toContain('expires=', 'owner=', 'signature=')
        ->and($data['pdfOptions'])->toBe(['maxPages' => 2000])
        ->and(config('livewire.temporary_file_upload.preview_mimes'))->toBe($previewMimes);
    $instance->unmountAction();
    $instance->mountAction('annotateImage', ['fileKey' => 'foreign'], ['schemaComponent' => $field->getKey()]);
    $schema = $instance->getSchema($instance->getMountedActionSchemaName());
    expect($schema->getComponents()[0]->getViewData()['annotationData'])->toHaveKey('error');

    $this->get($data['url'])->assertForbidden();
    $this->get('/filament-flex-fields/media/canvas/temporary-pdf/unknown.pdf')->assertForbidden();
});
