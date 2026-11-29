<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\Jobs;

use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\ImageEditModel;
use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\QueuedImageEdits;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class GenerateImageEdit implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout;

    public bool $failOnTimeout = true;

    public ?string $authorizer = null;

    /** @param array<string, mixed> $scope
     * @param  list<array{token: string, filename: string}>  $inputs
     * @param  array<string, mixed>  $options
     */
    public function __construct(
        public string $workspace,
        public array $scope,
        public string $id,
        public array $inputs,
        public string $prompt,
        public ImageEditModel $model,
        public array $options,
        string $connection,
        string $queue,
        ?string $authorizer = null,
    ) {
        $this->timeout = $model->timeout + 15;
        $this->authorizer = $authorizer;
        $this->onConnection($connection)->onQueue($queue);
    }

    public function handle(QueuedImageEdits $edits): void
    {
        $edits->run($this);
    }

    public function failed(?Throwable $error): void
    {
        app(QueuedImageEdits::class)->fail($this, $error ?? new \RuntimeException('The queued image edit did not finish.'));
    }
}
