<?php

declare(strict_types=1);

use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaFailure;
use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\ImageEditCandidate;
use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\ImageEditModel;
use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\ImageEditSessionStore;
use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\Jobs\GenerateImageEdit;
use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\QueuedImageEditAuthorizer;
use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\QueuedImageEdits;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Ai\AiServiceProvider;
use Laravel\Ai\Image;
use Laravel\Ai\Prompts\ImagePrompt;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;

beforeEach(function (): void {
    if (! class_exists(Image::class)) {
        $this->markTestSkipped('Optional Laravel AI SDK is not installed.');
    }
    app()->register(AiServiceProvider::class);
    request()->setLaravelSession(app('session.store'));
    config()->set('ai.providers.gemini', ['driver' => 'gemini', 'key' => 'test-only-not-a-real-key']);
    config()->set('queue.connections.images', ['driver' => 'database', 'retry_after' => 180, 'table' => 'jobs', 'queue' => 'default']);
    config()->set('filament-flex-fields.media_capture.ai_image_editor.queue_authorizer', TestQueuedImageEditAuthorizer::class);
    config()->set('livewire.temporary_file_upload.disk', 'local');
    Storage::fake('local');
    $this->store = app(ImageEditSessionStore::class);
    $this->scope = ['session' => 'test', 'actor' => 1, 'field' => 'gallery'];
    $this->workspace = $this->store->create($this->scope);
    $this->source = new ImageEditCandidate('source.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLbtAAAAABJRU5ErkJggg=='));
    $this->edits = app(QueuedImageEdits::class);
    $this->model = ImageEditModel::gemini();
    $this->id = (string) Str::uuid();
    $this->queued = null;
    Schema::create('jobs', function (Blueprint $table): void {
        $table->bigIncrements('id');
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });
    Bus::fake([GenerateImageEdit::class]);
    Image::fake([base64_encode($this->source->bytes)])->preventStrayImages();
});

it('fails closed before staging without a worker authorizer', function (): void {
    config()->set('filament-flex-fields.media_capture.ai_image_editor.queue_authorizer', null);

    expect(fn () => $this->edits->submit($this->workspace, $this->scope, $this->id, $this->source, 'Edit', $this->model, [], [], 'images', 'fff-ai-images'))
        ->toThrow(MediaFailure::class, 'Configure a queued image edit authorizer.');
    Bus::assertNotDispatched(GenerateImageEdit::class);
    Image::assertNothingGenerated();
});

it('rechecks revoked permission at execution and never sends the source to the provider', function (): void {
    Bus::swap(Bus::getFacadeRoot()->dispatcher);
    $this->edits->submit($this->workspace, $this->scope, $this->id, $this->source, 'Edit', $this->model, [], [], 'images', 'fff-ai-images');
    expect(DB::table('jobs')->where('queue', 'fff-ai-images')->count())->toBe(1);
    config()->set('tests.image_edit_allowed', false);
    app('queue.worker')->runNextJob('images', 'fff-ai-images', new WorkerOptions(timeout: 0));

    Image::assertNothingGenerated();
    expect(DB::table('jobs')->where('queue', 'fff-ai-images')->exists())->toBeFalse();
    expect($this->edits->status($this->workspace, $this->scope, $this->id))->toBe(['status' => 'failed', 'errorKey' => 'unavailable']);
    expect(FileUploadConfiguration::storage()->files(FileUploadConfiguration::path('', false)))->toHaveCount(1);
});

final class TestQueuedImageEditAuthorizer implements QueuedImageEditAuthorizer
{
    public function allows(array $scope): bool
    {
        return ($scope['actor'] ?? null) === 1 && config('tests.image_edit_allowed', true) === true;
    }
}

it('queues encrypted arguments and file identities without generating or persisting permanent images', function (): void {
    $queued = $this->edits->submit($this->workspace, $this->scope, $this->id, $this->source, 'Private prompt', $this->model, [$this->source], [], 'images', 'fff-ai-images');
    expect($queued)->toBe(['task' => $this->id, 'status' => 'queued']);
    Image::assertNothingGenerated();
    Bus::assertDispatched(GenerateImageEdit::class, function ($job): bool {
        $this->queued = $job;

        return $job instanceof ShouldBeEncrypted && $job->tries === 1 && $job->queue === 'fff-ai-images';
    });
    expect($this->queued->inputs)->toHaveCount(2);
    $jobId = app('queue')->connection('images')->push($this->queued);
    $payload = json_decode(DB::table('jobs')->where('id', $jobId)->value('payload'), true);
    expect($payload['data']['command'])->not->toContain('Private prompt');
    expect(app('encrypter')->decrypt($payload['data']['command']))->toContain('Private prompt');
    expect(json_encode($this->queued->inputs))->not->toContain(base64_encode($this->source->bytes));
    $this->queued->handle($this->edits);
    $complete = $this->edits->status($this->workspace, $this->scope, $this->id);
    expect($complete['status'])->toBe('complete')->and($complete['images'])->toHaveCount(1);
    Image::assertGenerated(fn (ImagePrompt $prompt): bool => $prompt->attachments->count() === 2);
    $files = FileUploadConfiguration::storage()->files(FileUploadConfiguration::path('', false));
    expect($files)->toHaveCount(3); // Workspace plus one output and its metadata; input copies are gone.
    $this->queued->handle($this->edits); // A redelivered job cannot issue a second paid request.
    expect($this->edits->status($this->workspace, $this->scope, $this->id))->toBe($complete);
});

it('cancels before worker execution when the modal closes and makes no provider request', function (): void {
    $this->edits->submit($this->workspace, $this->scope, $this->id, $this->source, 'Edit', $this->model, [], [], 'images', 'fff-ai-images');
    Bus::assertDispatched(GenerateImageEdit::class, function ($job): bool {
        $this->queued = $job;

        return true;
    });
    $this->store->discard($this->workspace, $this->scope);
    $this->queued->handle($this->edits);
    Image::assertNothingGenerated();
    expect(FileUploadConfiguration::storage()->files(FileUploadConfiguration::path('', false)))->toHaveCount(1);
});

it('does not stage a result after closure during generation', function (): void {
    $this->edits->submit($this->workspace, $this->scope, $this->id, $this->source, 'Edit', $this->model, [], [], 'images', 'fff-ai-images');
    Bus::assertDispatched(GenerateImageEdit::class, function ($job): bool {
        $this->queued = $job;

        return true;
    });
    Image::fake(function () {
        $this->store->discard($this->workspace, $this->scope);

        return base64_encode($this->source->bytes);
    })->preventStrayImages();
    $this->queued->handle($this->edits);
    expect(FileUploadConfiguration::storage()->files(FileUploadConfiguration::path('', false)))->toHaveCount(1);
});

it('rejects simultaneous jobs, synchronous connections, short visibility and foreign workspace scopes', function (): void {
    expect(fn () => $this->edits->submit($this->workspace, $this->scope, $this->id, $this->source, 'Edit', $this->model, [], [], 'sync', 'fff-ai-images'))->toThrow(MediaFailure::class);
    config()->set('queue.connections.short', ['driver' => 'database', 'retry_after' => 90]);
    expect(fn () => $this->edits->submit($this->workspace, $this->scope, $this->id, $this->source, 'Edit', $this->model, [], [], 'short', 'fff-ai-images'))->toThrow(MediaFailure::class);
    $this->edits->submit($this->workspace, $this->scope, $this->id, $this->source, 'Edit', $this->model, [], [], 'images', 'fff-ai-images');
    expect(fn () => $this->edits->submit($this->workspace, $this->scope, (string) Str::uuid(), $this->source, 'Edit', $this->model, [], [], 'images', 'fff-ai-images'))->toThrow(MediaFailure::class);
    expect(fn () => $this->edits->status($this->workspace, ['actor' => 2], $this->id))->toThrow(MediaFailure::class);
    Image::assertNothingGenerated();
});
