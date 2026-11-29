<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\ImageEditing;

use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaFailure;
use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\Jobs\GenerateImageEdit;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Throwable;

/** Queue state contains statuses/results only; sensitive job arguments are encrypted by Laravel. */
final class QueuedImageEdits
{
    /** @param array<string, mixed> $scope
     * @param  list<ImageEditCandidate>  $references
     * @param  array<string, mixed>  $options
     * @return array{task: string, status: string}
     */
    public function submit(string $workspace, array $scope, string $id, ImageEditCandidate $source, string $prompt,
        ImageEditModel $model, array $references, array $options, ?string $connection, string $queue, ?string $authorizer = null): array
    {
        $generator = app(LaravelAiImageGenerator::class);
        $generator->validate($source, $prompt, $model, $references, $options);
        $this->authorize($scope, $authorizer);
        $connection ??= config('queue.default');
        $configuration = is_string($connection) ? config('queue.connections.'.$connection) : null;
        if (! is_string($connection) || ! is_array($configuration) || in_array($configuration['driver'] ?? '', ['', 'sync', 'null', 'deferred', 'background'], true)
            || (isset($configuration['retry_after']) && $configuration['retry_after'] <= $model->timeout + 15)) {
            throw new MediaFailure('image_edit_queue_configuration', 'Configure a background queue with a visibility timeout longer than image generation.');
        }
        $store = app(ImageEditSessionStore::class);
        $store->assertRoom($workspace, $scope, count($references) + 1 + max([1, ...$model->counts]));
        $active = $this->activeKey($workspace);
        if (! Cache::add($active, $id, now()->addMinutes(30))) {
            throw new MediaFailure('image_edit_busy', 'An image edit is already queued.');
        }
        $inputs = [];
        try {
            foreach ([$source, ...$references] as $image) {
                $inputs[] = $store->stageInput($workspace, $scope, $image);
            }
            Cache::put($this->key($workspace, $id), ['status' => 'queued'], now()->addMinutes(30));
            Bus::dispatch(new GenerateImageEdit($workspace, $scope, $id, $inputs, $prompt, $model, $options, $connection, $queue, $authorizer));
        } catch (Throwable $error) {
            $store->release($workspace, $scope, array_column($inputs, 'filename'));
            Cache::forget($this->key($workspace, $id));
            $this->releaseActive($workspace, $id);
            throw $error;
        }

        return ['task' => $id, 'status' => 'queued'];
    }

    /** @param array<string, mixed> $scope
     * @return array<string, mixed>
     */
    public function status(string $workspace, array $scope, string $id): array
    {
        app(ImageEditSessionStore::class)->assertOpen($workspace, $scope);
        $value = Cache::get($this->key($workspace, $id));

        return is_array($value) ? $value : ['status' => 'failed', 'errorKey' => 'unavailable'];
    }

    public function run(GenerateImageEdit $job): void
    {
        Cache::lock($this->key($job->workspace, $job->id).':run', $job->timeout + 30)->get(function () use ($job): void {
            $state = Cache::get($this->key($job->workspace, $job->id));
            if (! is_array($state) || ($state['status'] ?? null) !== 'queued') {
                return; // At-least-once delivery must never repeat an uncertain paid request.
            }
            Cache::put($this->key($job->workspace, $job->id), ['status' => 'running'], now()->addMinutes(30));
            $store = app(ImageEditSessionStore::class);
            try {
                $store->assertOpen($job->workspace, $job->scope);
                $this->authorize($job->scope, $job->authorizer);
                $store->assertRoom($job->workspace, $job->scope, max([1, ...$job->model->counts]));
                $inputs = [];
                foreach ($job->inputs as $input) {
                    $inputs[] = $store->input($job->workspace, $job->scope, $input['token']);
                }
                $source = array_shift($inputs);
                if (! $source instanceof ImageEditCandidate) {
                    throw new MediaFailure('image_edit_source', 'The queued source is unavailable.');
                }
                $images = app(LaravelAiImageGenerator::class)->generate($source, $job->prompt, $job->model, $inputs, $job->options);
                $this->authorize($job->scope, $job->authorizer);
                $previews = [];
                foreach ($images as $image) {
                    $previews[] = $store->stage($job->workspace, $job->scope, $image)->toArray();
                }
                Cache::put($this->key($job->workspace, $job->id), ['status' => 'complete', 'images' => $previews], now()->addMinutes(30));
            } catch (Throwable $error) {
                $this->fail($job, $error);
            } finally {
                $this->releaseInputs($job);
                $this->releaseActive($job->workspace, $job->id);
            }
        });
    }

    public function fail(GenerateImageEdit $job, Throwable $error): void
    {
        Cache::put($this->key($job->workspace, $job->id), ['status' => 'failed', 'errorKey' => match (true) {
            $error instanceof RateLimitedException => 'provider_limited',
            $error instanceof InsufficientCreditsException => 'provider_credits',
            $error instanceof MediaFailure && in_array($error->reason, ['image_edit_closed', 'image_edit_workspace_invalid', 'image_edit_queue_denied', 'image_edit_queue_authorizer'], true) => 'unavailable',
            default => 'uncertain',
        }], now()->addMinutes(30));
        $this->releaseInputs($job);
        $this->releaseActive($job->workspace, $job->id);
    }

    /** @param array<string, mixed> $scope */
    private function authorize(array $scope, ?string $authorizer): void
    {
        $authorizer ??= config('filament-flex-fields.media_capture.ai_image_editor.queue_authorizer');
        if (! is_string($authorizer) || ! is_a($authorizer, QueuedImageEditAuthorizer::class, true)) {
            throw new MediaFailure('image_edit_queue_authorizer', 'Configure a queued image edit authorizer.');
        }
        if (! app($authorizer)->allows($scope)) {
            throw new MediaFailure('image_edit_queue_denied', 'The actor no longer has access to edit the source image.');
        }
    }

    private function releaseInputs(GenerateImageEdit $job): void
    {
        try {
            app(ImageEditSessionStore::class)->release($job->workspace, $job->scope, array_column($job->inputs, 'filename'));
        } catch (Throwable) {
            // The workspace may already be closed/pruned. Its normal retention
            // covers storage failures; never delete outside its ownership list.
        }
    }

    private function releaseActive(string $workspace, string $id): void
    {
        $key = $this->activeKey($workspace);
        if (Cache::get($key) === $id) {
            Cache::forget($key);
        }
    }

    private function key(string $workspace, string $id): string
    {
        return 'fff-ai-image-task:'.hash('sha256', $workspace.'|'.$id);
    }

    private function activeKey(string $workspace): string
    {
        return 'fff-ai-image-active:'.hash('sha256', $workspace);
    }
}
