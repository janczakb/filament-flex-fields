<?php

use Bjanczak\FilamentFlexFields\Filament\Actions\EditImageWithAiAction;
use Bjanczak\FilamentFlexFields\Filament\Forms\Components\FlexImageUpload;
use Bjanczak\FilamentFlexFields\Filament\Forms\Components\Spatie\FlexSpatieMediaLibraryFileUpload;
use Bjanczak\FilamentFlexFields\Support\FileUpload\Media\Storage\UploadManifestRepository;
use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\ImageEditModel;
use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\Jobs\GenerateImageEdit;
use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\QueuedImageEditAuthorizer;
use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\QueuedImageEdits;
use Bjanczak\FilamentFlexFields\Support\Media\Images\ImageConversion;
use Bjanczak\FilamentFlexFields\Support\Media\Images\Queue\GenerateImageConversions;
use Bjanczak\FilamentFlexFields\Support\Media\Images\Queue\QueuedImageConversions;
use Bjanczak\FilamentFlexFields\Tests\Support\TestableFileViewerForm;
use Bjanczak\FilamentFlexFields\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Ai\AiServiceProvider;
use Laravel\Ai\Image;
use Laravel\Ai\Prompts\ImagePrompt;
use Illuminate\Support\ViewErrorBag;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\MediaLibrary\Conversions\FileManipulator;
use Spatie\MediaLibrary\Conversions\Jobs\PerformConversionsJob;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\MediaLibraryServiceProvider;

final class AiImageDraftIntegrationTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), MediaLibraryServiceProvider::class, ...(class_exists(AiServiceProvider::class) ? [AiServiceProvider::class] : [])];
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (! class_exists(Image::class)) {
            $this->markTestSkipped('Optional Laravel AI SDK is not installed.');
        }
        config()->set('logging.default', 'stderr');
        config()->set('ai.providers.openai', ['driver' => 'openai', 'key' => 'test-only-not-a-real-key']);
        Image::fake([base64_encode(file_get_contents(__DIR__.'/../../resources/images/location/car.png'))])->preventStrayImages();

        Storage::fake('local');
        Storage::fake('public');
        config()->set('livewire.temporary_file_upload.disk', 'local');
        config()->set('media-library.disk_name', 'public');
        config()->set('media-library.queue_conversions_by_default', false);
        request()->setLaravelSession(app('session')->driver());
    }

    public function test_disk_draft_replacement_and_native_conversions(): void
    {
        TestableFileViewerForm::$formSchema = [FlexImageUpload::make('photos')->multiple()->disk('public')->visibility('public')
            ->directory('images')->createFormStrategy()->imageConversions([new ImageConversion('thumb', 32, 32)])
            ->aiImageEditor($this->generator())];
        $wire = Livewire::test(TestableFileViewerForm::class)
            ->upload('data.photos.first', [UploadedFile::fake()->image('first.jpg', 128, 128)])
            ->upload('data.photos.second', [UploadedFile::fake()->image('second.jpg', 128, 128)]);
        $instance = $wire->instance();
        $field = $instance->getSchema('form')->getComponent('photos');
        $this->apply($instance, $field, 'first');
        $raw = $field->getRawState();
        $this->assertSame('second', array_key_last($raw));
        $this->assertSame('first-edit-1.png', reset($raw)->getClientOriginalName());
        $this->assertSame([], Storage::disk('public')->allFiles());
        $field->saveUploadedFiles();
        $saved = array_values($field->getRawState());
        $manifest = app(UploadManifestRepository::class)->read('public', $saved[0]);
        $this->assertNotNull($manifest);
        Storage::disk('public')->assertExists([$manifest->original->path, $manifest->variants['thumb']->path]);
        $this->assertSame('image/png', getimagesizefromstring(Storage::disk('public')->get($manifest->original->path))['mime']);
    }

    public static function spatieConversionModes(): array
    {
        return ['synchronous' => [false], 'queued' => [true]];
    }

    #[DataProvider('spatieConversionModes')]
    public function test_spatie_single_file_acceptance_uses_native_conversions(bool $queued): void
    {
        Schema::create('ai_editing_test_records', function (Blueprint $table): void {
            $table->id();
            $table->timestamps();
        });
        $migration = dirname((new ReflectionClass(MediaLibraryServiceProvider::class))->getFileName(), 2)
            .'/database/migrations/create_media_table.php.stub';
        (require $migration)->up();
        $record = AiEditingTestRecord::create();
        $original = $record->addMediaFromString(file_get_contents(dirname(__DIR__, 2).'/resources/images/location/scooter.png'))
            ->usingFileName('Original.png')->toMediaCollection('portrait');
        if ($queued) {
            config()->set('tests.ai_spatie_queued', true);
            Bus::fake([PerformConversionsJob::class]);
        }
        TestableFileViewerForm::$formSchema = [FlexSpatieMediaLibraryFileUpload::make('photos')->collection('portrait')
            ->disk('public')->visibility('public')->preserveFilenames()->aiImageEditor($this->generator())];
        $instance = Livewire::test(TestableFileViewerForm::class, ['record' => $record])->instance();
        $schema = $instance->getSchema('form');
        $field = $schema->getComponent('photos');
        $key = array_key_first($field->getRawState());
        $this->assertNotNull($key);
        $this->apply($instance, $field, $key);
        $this->assertInstanceOf(TemporaryUploadedFile::class, array_values($field->getRawState())[0]);
        $this->assertSame($original->uuid, $record->fresh()->getFirstMedia('portrait')->uuid);
        if ($queued) {
            Bus::assertNotDispatched(PerformConversionsJob::class);
        }
        $schema->getState();
        $media = $record->fresh()->getMedia('portrait')->first(fn (Media $media) => $media->uuid !== $original->uuid);
        $this->assertNotNull($media);
        $this->assertNotSame($original->uuid, $media->uuid);
        if ($queued) {
            $this->assertFalse($media->hasGeneratedConversion('small'));
            Bus::assertDispatchedTimes(PerformConversionsJob::class, 1);
            $job = Bus::dispatched(PerformConversionsJob::class)->first();
            $job->handle(app(FileManipulator::class));
            $media->refresh();
        }
        $this->assertTrue($media->hasGeneratedConversion('small'));
        Storage::disk($media->disk)->assertExists($media->getPathRelativeToRoot('small'));
    }

    public function test_accepted_edit_queues_a_conversion_for_the_replacement(): void
    {
        $record = $this->storedImageRecord();
        Storage::fake('journal');
        config()->set('filament-flex-fields.media_capture.images.queue.journal_disk', 'journal');
        config()->set('queue.default', 'images');
        config()->set('queue.connections.images', ['driver' => 'database', 'retry_after' => 180]);
        Bus::fake([GenerateImageConversions::class]);
        TestableFileViewerForm::$formSchema = [FlexImageUpload::make('photos')->disk('public')->visibility('public')
            ->directory('images')->imageConversions([new ImageConversion('thumb', 32, 32)])
            ->previewConversion('thumb')->queueImageConversions()->aiImageEditor($this->generator())];
        $instance = Livewire::test(TestableFileViewerForm::class, ['record' => $record])->instance();
        $field = $instance->getSchema('form')->getComponent('photos');
        $this->apply($instance, $field, array_key_first($field->getRawState()));
        Bus::assertNotDispatched(GenerateImageConversions::class);
        $field->saveUploadedFiles();
        $saved = array_values($field->getRawState())[0];
        Bus::assertNotDispatched(GenerateImageConversions::class);
        $record->update(['photos' => $saved, 'image_revision' => 2]);
        Bus::assertDispatchedTimes(GenerateImageConversions::class, 1);
        $job = Bus::dispatched(GenerateImageConversions::class)->first();
        Storage::disk('public')->assertExists($saved);
        $manifest = app(UploadManifestRepository::class)->read('public', $saved);
        $this->assertSame($saved, $manifest->original->path);
        $reloaded = Livewire::test(TestableFileViewerForm::class, ['record' => $record->fresh()])->instance();
        $freshField = $reloaded->getSchema('form')->getComponent('photos');
        $pending = array_values($freshField->getUploadedFiles())[0];
        $this->assertSame('queued', $pending['processingStatus']);
        $job->handle(app(QueuedImageConversions::class));
        $files = $freshField->getUploadedFiles();
        $ready = array_values($files)[0];
        $this->assertSame('ready', $ready['processingStatus']);
        $this->assertNotSame($pending['url'], $ready['url']);
        $job->handle(app(QueuedImageConversions::class));
        $this->assertSame($files, $freshField->getUploadedFiles());
    }

    public function test_an_open_editor_in_another_tab_cannot_apply_after_the_persisted_image_revision_changes(): void
    {
        $record = $this->storedImageRecord();
        $output = base64_encode(file_get_contents(dirname(__DIR__, 2).'/resources/images/location/car.png'));
        Image::fake([$output, $output])->preventStrayImages();
        $makeField = fn () => FlexImageUpload::make('photos')->disk('public')->visibility('public')
            ->aiImageRevisionUsing(fn (AiEditingTestRecord $record): string => (string) $record->fresh()?->image_revision)
            ->aiImageEditor($this->generator());
        TestableFileViewerForm::$formSchema = [$makeField()];
        $first = Livewire::test(TestableFileViewerForm::class, ['record' => $record])->instance();
        TestableFileViewerForm::$formSchema = [$makeField()];
        $second = Livewire::test(TestableFileViewerForm::class, ['record' => $record])->instance();
        $this->assertNotSame($first->getId(), $second->getId());
        $secondField = $second->getSchema('form')->getComponent('photos');
        $key = array_key_first($secondField->getRawState());
        request()->setLaravelSession(app('session')->driver());
        $second->mountAction('editImageWithAi', ['fileKey' => $key], ['schemaComponent' => $secondField->getKey()]);
        $view = $second->getSchema($second->getMountedActionSchemaName())->getComponents()[0];
        $context = ['schemaComponent' => $view->getKey()];
        $workspace = $view->getViewData()['imageWorkspace'];
        $generated = $second->mountAction('performImageEdit', ['prompt' => 'Edit in second tab', 'workspace' => $workspace,
            'model' => 'openai', 'requestId' => (string) Str::uuid(), 'options' => [], 'referenceNames' => []], $context);
        $this->assertArrayHasKey('images', $generated, json_encode($generated));

        $firstField = $first->getSchema('form')->getComponent('photos');
        $this->apply($first, $firstField, array_key_first($firstField->getRawState()));
        $firstField->saveUploadedFiles();
        $replacement = array_values($firstField->getRawState())[0];
        $record->update(['photos' => $replacement, 'image_revision' => 2]);

        $denied = $second->mountAction('applyImageEdit', ['workspace' => $workspace, 'token' => $generated['images'][0]['token']], $context);
        $this->assertArrayHasKey('error', $denied);
        $this->assertSame('original.png', $secondField->getRawState()[$key]);
        $this->assertSame($replacement, $record->fresh()->photos);
    }

    private function storedImageRecord(): AiEditingTestRecord
    {
        Schema::create('ai_editing_test_records', function (Blueprint $table): void {
            $table->id();
            $table->string('photos');
            $table->unsignedInteger('image_revision');
            $table->timestamps();
        });
        Storage::disk('public')->put('original.png', file_get_contents(dirname(__DIR__, 2).'/resources/images/location/scooter.png'));

        return AiEditingTestRecord::create(['photos' => 'original.png', 'image_revision' => 1]);
    }

    public function test_reference_uploads_are_read_from_native_action_state_and_forwarded_to_the_sdk(): void
    {
        TestableFileViewerForm::$formSchema = [FlexImageUpload::make('photos')->disk('public')->visibility('public')
            ->createFormStrategy()->aiImageEditor($this->generator())];
        $wire = Livewire::test(TestableFileViewerForm::class)
            ->upload('data.photos.first', [UploadedFile::fake()->image('first.jpg', 128, 128)])
            ->upload('data.reference', [UploadedFile::fake()->image('reference.jpg', 64, 64)]);
        $instance = $wire->instance();
        $field = $instance->getSchema('form')->getComponent('photos');
        request()->setLaravelSession(app('session')->driver());
        $instance->mountAction('editImageWithAi', ['fileKey' => 'first'], ['schemaComponent' => $field->getKey()]);
        $schema = $instance->getSchema($instance->getMountedActionSchemaName());
        $view = $schema->getComponents()[0];
        // Direct view rendering runs outside Livewire's render lifecycle.
        view()->share('errors', (new ViewErrorBag)->put('default', $instance->getErrorBag()));
        $html = $view->toHtml();
        $this->assertStringContainsString('Discard changes', $html);
        $this->assertStringContainsString('Use this version', $html);
        $this->assertStringContainsString('data-fff-image-reference-state="mountedActions.0.data.imageReferences"', $html);
        $document = new DOMDocument;
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $this->assertSame(4, $xpath->query('//div[contains(concat(" ", normalize-space(@class), " "), " fff-flex-textarea__toolbar ")]//*[@data-fff-ai-setting]')->length);
        $this->assertSame(1, $xpath->query('//div[contains(concat(" ", normalize-space(@class), " "), " fff-flex-textarea__shell ")]//input[@data-fff-image-reference-input]')->length);
        data_set($instance->mountedActions, '0.data.imageReferences', [$instance->data['reference']]);
        $request = ['prompt' => 'Use the reference glasses', 'model' => 'openai',
            'workspace' => $view->getViewData()['imageWorkspace'], 'requestId' => (string) Str::uuid(), 'options' => [], 'referenceNames' => [$instance->data['reference']->getFilename()]];
        $context = ['schemaComponent' => $view->getKey()];
        $result = $instance->mountAction('performImageEdit', $request, $context);
        $this->assertArrayHasKey('images', $result, json_encode($result));
        Image::assertGenerated(fn (ImagePrompt $prompt): bool => $prompt->attachments->count() === 2);
        $again = $instance->mountAction('performImageEdit', $request, $context);
        $this->assertSame($result, $again);
        // preventStrayImages would reject a second SDK call; the repeated request
        // must return the same staged token rather than a second generation.
        $this->assertInstanceOf(TemporaryUploadedFile::class, $field->getRawState()['first']);
    }

    public function test_queued_action_polls_and_accepts_through_the_same_native_workspace(): void
    {
        config()->set('queue.connections.images', ['driver' => 'database', 'retry_after' => 180]);
        Bus::fake([GenerateImageEdit::class]);
        TestableFileViewerForm::$formSchema = [FlexImageUpload::make('photos')->disk('public')->visibility('public')
            ->createFormStrategy()->aiImageEditor(fn (EditImageWithAiAction $action) => $action->models([ImageEditModel::openAi()])
            ->queue(connection: 'images', authorizer: AiEditingTestAuthorizer::class))];
        $instance = Livewire::test(TestableFileViewerForm::class)
            ->upload('data.photos.first', [UploadedFile::fake()->image('first.jpg', 128, 128)])->instance();
        $field = $instance->getSchema('form')->getComponent('photos');
        request()->setLaravelSession(app('session')->driver());
        $instance->mountAction('editImageWithAi', ['fileKey' => 'first'], ['schemaComponent' => $field->getKey()]);
        $view = $instance->getSchema($instance->getMountedActionSchemaName())->getComponents()[0];
        $workspace = $view->getViewData()['imageWorkspace'];
        $context = ['schemaComponent' => $view->getKey()];
        $id = (string) Str::uuid();
        $result = $instance->mountAction('performImageEdit', ['workspace' => $workspace, 'requestId' => $id,
            'prompt' => 'Queued edit', 'model' => 'openai', 'options' => [], 'referenceNames' => []], $context);
        $this->assertSame(['task' => $id, 'status' => 'queued'], $result);
        $this->assertSame('queued', $instance->mountAction('pollImageEdit', ['workspace' => $workspace, 'task' => $id], $context)['status']);
        $job = null;
        Bus::assertDispatched(GenerateImageEdit::class, function ($value) use (&$job): bool {
            $job = $value;

            return true;
        });
        $job->handle(app(QueuedImageEdits::class));
        $ready = $instance->mountAction('pollImageEdit', ['workspace' => $workspace, 'task' => $id], $context);
        $this->assertSame('complete', $ready['status']);
        $this->assertArrayHasKey('first', $field->getRawState());
        $selected = $instance->mountAction('applyImageEdit', ['workspace' => $workspace, 'token' => $ready['images'][0]['token']], $context);
        $this->assertSame(['applied' => true], $selected);
        $this->assertArrayNotHasKey('first', $field->getRawState());
        $this->assertInstanceOf(TemporaryUploadedFile::class, array_values($field->getRawState())[0]);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_reference_admission_rejects_the_configured_limit_on_the_server(): void
    {
        TestableFileViewerForm::$formSchema = [FlexImageUpload::make('photos')->disk('public')->visibility('public')
            ->createFormStrategy()->aiImageEditor($this->generator())];
        $instance = Livewire::test(TestableFileViewerForm::class)
            ->upload('data.photos.first', [UploadedFile::fake()->image('first.jpg', 128, 128)])
            ->upload('data.reference', [UploadedFile::fake()->image('reference.jpg', 64, 64)])->instance();
        $field = $instance->getSchema('form')->getComponent('photos');
        request()->setLaravelSession(app('session')->driver());
        $instance->mountAction('editImageWithAi', ['fileKey' => 'first'], ['schemaComponent' => $field->getKey()]);
        $view = $instance->getSchema($instance->getMountedActionSchemaName())->getComponents()[0];
        $workspace = $view->getViewData()['imageWorkspace'];
        $context = ['schemaComponent' => $view->getKey()];
        data_set($instance->mountedActions, '0.data.imageReferences', array_fill(0, 4, $instance->data['reference']));
        $denied = $instance->mountAction('admitImageReferences', ['workspace' => $workspace, 'model' => 'openai'], $context);
        $this->assertArrayHasKey('error', $denied);
        data_set($instance->mountedActions, '0.data.imageReferences', [$instance->data['reference']]);
        $this->assertSame(['admitted' => true], $instance->mountAction('admitImageReferences', ['workspace' => $workspace, 'model' => 'openai'], $context));
        $manifests = array_filter(FileUploadConfiguration::storage()->allFiles(), fn ($path): bool => str_contains($path, 'fff-ai-workspace-'));
        $this->assertCount(1, $manifests);
        Image::assertNothingGenerated();
    }

    private function generator(): Closure
    {
        return static fn (EditImageWithAiAction $action) => $action->models([ImageEditModel::openAi()]);
    }

    private function apply($instance, $field, string $key): void
    {
        request()->setLaravelSession(app('session')->driver());
        $instance->mountAction('editImageWithAi', ['fileKey' => $key], ['schemaComponent' => $field->getKey()]);
        $workspace = $instance->getSchema($instance->getMountedActionSchemaName())->getComponents()[0];
        $context = ['schemaComponent' => $workspace->getKey()];
        $workspaceToken = $workspace->getViewData()['imageWorkspace'];
        $generated = $instance->mountAction('performImageEdit', ['prompt' => 'Modify the source', 'workspace' => $workspaceToken,
            'model' => 'openai', 'requestId' => (string) Str::uuid(), 'options' => [], 'referenceNames' => []], $context);
        $this->assertArrayHasKey('images', $generated, json_encode($generated));
        $token = $generated['images'][0]['token'];
        $denied = $instance->mountAction('applyImageEdit', ['workspace' => $workspaceToken, 'token' => 'invalid'], $context);
        $this->assertArrayHasKey('error', $denied);
        $this->assertArrayHasKey($key, $field->getRawState());
        $applied = $instance->mountAction('applyImageEdit', ['workspace' => $workspaceToken, 'token' => $token], $context);
        $this->assertSame(['applied' => true], $applied);
        $this->assertArrayNotHasKey($key, $field->getRawState());
    }
}

final class AiEditingTestRecord extends Model implements HasMedia
{
    use InteractsWithMedia;

    protected $guarded = [];

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('portrait')->useDisk('public')->singleFile();
    }

    public function registerMediaConversions(?Media $media = null): void
    {
        $conversion = $this->addMediaConversion('small')->width(12)->height(12);
        if (config('tests.ai_spatie_queued', false)) {
            $conversion->queued();
        } else {
            $conversion->nonQueued();
        }
    }
}

final class AiEditingTestAuthorizer implements QueuedImageEditAuthorizer
{
    public function allows(array $scope): bool
    {
        return data_get($scope, 'resource.field') === 'data.photos';
    }
}
