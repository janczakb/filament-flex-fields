<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Filament\Actions;

use Bjanczak\FilamentFlexFields\Filament\Forms\Components\FlexTextareaField;
use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaFailure;
use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\ImageEditCandidate;
use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\ImageEditInput;
use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\ImageEditModel;
use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\ImageEditModels;
use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\ImageEditPreview;
use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\ImageEditSessionStore;
use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\LaravelAiImageGenerator;
use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\QueuedImageEdits;
use Bjanczak\FilamentFlexFields\Support\Translations;
use Closure;
use Filament\Forms\Components\Hidden;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Support\Enums\Width;
use Filament\Support\Livewire\Partials\PartialsComponentHook;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Livewire\Component as LivewireComponent;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Throwable;

class EditImageWithAiAction extends Action
{
    protected ?Closure $imageSource = null;

    protected ?Closure $imageInput = null;

    protected ?Closure $workspaceScope = null;

    protected ?Closure $acceptImageCandidate = null;

    protected ?Closure $admitImageCandidate = null;

    protected bool $queueImageEdits = false;

    protected ?string $imageQueueConnection = null;

    protected string $imageQueue = 'fff-ai-images';

    protected ?string $imageQueueAuthorizer = null;

    public function queue(bool $enabled = true, ?string $connection = null, string $queue = 'fff-ai-images', ?string $authorizer = null): static
    {
        if ($queue === '' || strlen($queue) > 128 || preg_match('/[\x00-\x20\x7f]/', $queue)) {
            throw new \InvalidArgumentException('An image queue requires a bounded queue name.');
        }
        $this->queueImageEdits = $enabled;
        $this->imageQueueConnection = $connection;
        $this->imageQueue = $queue;
        $this->imageQueueAuthorizer = $authorizer;

        return $this;
    }

    /** @var list<ImageEditModel>|null */
    protected ?array $editingModels = null;

    public static function getDefaultName(): ?string
    {
        return 'editImageWithAi';
    }

    public function sourceUsing(Closure $resolve): static
    {
        $this->imageSource = $resolve;

        return $this;
    }

    /** Resolve original bytes from an authorized resource, not from its display URL. */
    public function sourceImageUsing(Closure $resolve): static
    {
        $this->imageInput = $resolve;

        return $this;
    }

    /** Bind temporary workspaces to an application-owned media identity/revision. */
    public function workspaceScopeUsing(Closure $resolve): static
    {
        $this->workspaceScope = $resolve;

        return $this;
    }

    /** The callback receives an admitted temporary upload; it decides when to persist it. */
    public function acceptUsing(Closure $accept): static
    {
        $this->acceptImageCandidate = $accept;

        return $this;
    }

    /** Validate without mutating application state; failures keep the editing session open. */
    public function admitUsing(Closure $validate): static
    {
        $this->admitImageCandidate = $validate;

        return $this;
    }

    /** @param list<ImageEditModel> $models */
    public function models(array $models): static
    {
        $ids = [];
        foreach ($models as $model) {
            if (! $model instanceof ImageEditModel || isset($ids[$model->id])) {
                throw new \InvalidArgumentException('Image editing models require unique capability descriptors.');
            }
            $ids[$model->id] = true;
        }
        $this->editingModels = $models;

        return $this;
    }

    /** @return array<string, ImageEditModel> */
    public function availableModels(): array
    {
        $registry = app(ImageEditModels::class);
        $models = [];
        foreach ($this->editingModels ?? $registry->configured() as $model) {
            if ($registry->available($model)) {
                $models[$model->id] = $model;
            }
        }

        return $models;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(fn (): string => self::text('open'))
            ->icon('hugeicons-ai-magic')
            ->visible(fn (): bool => $this->availableModels() !== [])
            ->modalWidth(Width::Screen)
            ->modalHeading('')
            ->modalCloseButton(false)
            ->modalSubmitAction(false)
            ->modalCancelAction(false)
            ->modalFooterActions([])
            ->closeModalByClickingAway(false)
            ->closeModalByEscaping(false)
            ->modalAutofocus(false)
            ->extraModalWindowAttributes(fn (): array => [
                'class' => 'fff-ai-image-window', 'aria-label' => self::text('open'),
                'style' => 'position:fixed;inset:0;width:100vw;height:100dvh;opacity:0', 'wire:ignore.self' => true,
            ])
            ->schema(fn (array $arguments): array => $this->workspace($arguments));
    }

    /** @param array<string, mixed> $arguments
     * @return list<View>
     */
    private function workspace(array $arguments): array
    {
        $sourceArguments = $arguments;
        $models = $this->availableModels();
        $source = $models !== [] && $this->imageInput !== null ? $this->resolveSource($arguments) : null;
        $existingWorkspace = $this->getRawData()['_imageWorkspace'] ?? null;
        $workspace = $source !== null ? (is_string($existingWorkspace) ? $existingWorkspace : app(ImageEditSessionStore::class)->create($this->scope($arguments))) : null;
        $prompt = FlexTextareaField::make('imagePrompt')->hiddenLabel()->label(self::text('prompt'))
            ->placeholder(self::text('prompt'))->rows(1)->autosize()->focusOutline(false)->rounding('xl')
            ->maxLength(2000)->dehydrated(false)
            ->toolbarContent(fn () => view('filament-flex-fields::media.ai-image-settings'))
            ->inputHeaderContent(fn () => view('filament-flex-fields::media.ai-image-references'))
            ->toolbarAction(Action::make('attachImageReference')->label(self::text('references'))->icon('hugeicons-attachment-01')
                ->iconButton()->alpineClickHandler('$el.closest(\'.fff-flex-textarea\').querySelector(\'[data-fff-image-reference-input]\').click()')
                ->extraAttributes(['x-show' => 'profile?.maxReferences > 0', 'x-bind:disabled' => 'generating || applying || uploadingReference || referenceLimitReached',
                    'x-bind:aria-label' => 'referenceButtonLabel', 'x-bind:title' => 'referenceButtonLabel']))
            ->submitAction(Action::make('generateImage')->label(self::text('generate'))->icon('hugeicons-arrow-right-01')->iconButton()
                ->extraAttributes(['data-fff-image-submit' => '',
                    'x-bind:aria-disabled' => '(!canSubmit || generating || applying || uploadingReference).toString()',
                    'x-bind:class' => "{ 'fi-disabled': !canSubmit || generating || applying || uploadingReference }"])
                ->alpineClickHandler('submitEdit()'));

        return [View::make('filament-flex-fields::media.ai-image-workspace')->key('aiImageWorkspace')->columnSpanFull()
            ->registerActions([
                Action::make('performImageEdit')->action(fn (array $arguments, Get $get): array => $this->generate($sourceArguments, $arguments, $get('imageReferences') ?? [])),
                Action::make('pollImageEdit')->action(fn (array $arguments): array => $this->poll($sourceArguments, $arguments)),
                Action::make('admitImageReferences')->action(fn (array $arguments, Get $get): array => $this->admitReferences($sourceArguments, $arguments, $get('imageReferences') ?? [])),
                Action::make('applyImageEdit')->action(fn (array $arguments): array => $this->apply($sourceArguments, $arguments)),
                Action::make('discardImageEdits')->action(fn (array $arguments): array => $this->discard($sourceArguments, $arguments)),
            ])
            ->viewData(['imageSource' => $source?->toArray(), 'imageEditEnabled' => $source !== null,
                'imageWorkspace' => $workspace, 'imageCanAccept' => $this->acceptImageCandidate !== null, 'imageModels' => array_map(fn (ImageEditModel $model): array => $model->toArray(), $models)])
            ->schema($source !== null ? [Hidden::make('_imageWorkspace')->default($workspace)->dehydrated(false), $prompt->columnSpanFull()] : [])];
    }

    /** @param array<string, mixed> $arguments */
    private function resolveSource(array $arguments): ?ImageEditPreview
    {
        if ($this->imageSource === null || $this->isDisabled() || ! $this->isAuthorized()) {
            return null;
        }
        $source = $this->evaluate($this->imageSource, ['arguments' => $arguments]);

        return $source instanceof ImageEditPreview ? $source : null;
    }

    /** @param array<string, mixed> $sourceArguments
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     */
    private function generate(array $sourceArguments, array $request, mixed $references): array
    {
        $this->keepWorkspaceMounted();
        $prompt = $request['prompt'] ?? null;
        $modelId = $request['model'] ?? null;
        $workspace = $request['workspace'] ?? null;
        $requestId = $request['requestId'] ?? null;
        $models = $this->availableModels();
        if (! is_string($prompt) || strlen($prompt) > 8000 || mb_strlen(trim($prompt)) > 2000 || trim($prompt) === '') {
            return ['error' => self::text('invalid_prompt')];
        }
        if (! is_string($modelId) || ! isset($models[$modelId]) || ! is_string($workspace)
            || ! is_string($requestId) || ! preg_match('/^[a-zA-Z0-9-]{16,64}$/D', $requestId)
            || ! is_array($references) || count($references) > 13
            || ! is_array($request['options'] ?? [])) {
            return ['error' => self::text('invalid_model')];
        }
        try {
            if ($this->resolveSource($sourceArguments) === null || $this->imageInput === null) {
                return ['error' => self::text('unavailable')];
            }
            $scope = $this->scope($sourceArguments);
            app(ImageEditSessionStore::class)->assertOpen($workspace, $scope);
            $cacheKey = 'fff-ai-edit:'.hash('sha256', $workspace.$requestId);

            return Cache::lock('fff-ai-generating:'.hash('sha256', $workspace), $models[$modelId]->timeout + 30)
                ->get(function () use ($cacheKey, $workspace, $scope, $sourceArguments, $request, $references, $models, $modelId, $prompt, $requestId): array {
                    $previous = Cache::get($cacheKey);
                    if (is_array($previous)) {
                        return $previous;
                    }
                    $sourceToken = $request['sourceToken'] ?? null;
                    $source = $sourceToken === null ? $this->evaluate($this->imageInput, ['arguments' => $sourceArguments])
                        : (is_string($sourceToken) ? app(ImageEditSessionStore::class)->input($workspace, $scope, $sourceToken) : null);
                    if (! $source instanceof ImageEditCandidate) {
                        throw new MediaFailure('image_edit_source', 'The authorized source is unavailable.');
                    }
                    $referenceNames = $request['referenceNames'] ?? null;
                    if (! is_array($referenceNames) || ! array_is_list($referenceNames) || count($referenceNames) > $models[$modelId]->maxReferences
                        || count(array_unique($referenceNames, SORT_REGULAR)) !== count($referenceNames)) {
                        throw new MediaFailure('image_edit_reference', 'Invalid reference selection.');
                    }
                    $inputs = [];
                    foreach ($references as $reference) {
                        if (! $reference instanceof TemporaryUploadedFile || ! $reference->exists()) {
                            throw new MediaFailure('image_edit_reference', 'An image reference is unavailable.');
                        }
                        if (! in_array($reference->getFilename(), $referenceNames, true)) {
                            continue;
                        }
                        $inputs[] = ImageEditInput::read($reference->readStream(), $reference->getClientOriginalName());
                    }
                    if (count($inputs) !== count($referenceNames)) {
                        throw new MediaFailure('image_edit_reference', 'An image reference is unavailable.');
                    }
                    // Do not automatically retry a paid provider call after an uncertain response.
                    Cache::put($cacheKey, ['error' => self::text('uncertain')], now()->addMinutes(30));
                    $generator = app(LaravelAiImageGenerator::class);
                    $settings = $generator->validate($source, $prompt, $models[$modelId], $inputs, $request['options'] ?? []);
                    if ($this->queueImageEdits) {
                        $result = app(QueuedImageEdits::class)->submit($workspace, $scope, $requestId, $source, $prompt,
                            $models[$modelId], $inputs, $request['options'] ?? [], $this->imageQueueConnection, $this->imageQueue, $this->imageQueueAuthorizer);
                        Cache::put($cacheKey, $result, now()->addMinutes(30));

                        return $result;
                    }
                    app(ImageEditSessionStore::class)->assertRoom($workspace, $scope, $settings['count']);
                    $images = app(LaravelAiImageGenerator::class)->generate($source, $prompt, $models[$modelId], $inputs, $request['options'] ?? []);
                    $previews = [];
                    foreach ($images as $image) {
                        $previews[] = app(ImageEditSessionStore::class)->stage($workspace, $scope, $image)->toArray();
                    }
                    $result = ['images' => $previews];
                    Cache::put($cacheKey, $result, now()->addMinutes(30));

                    return $result;
                }) ?: ['error' => self::text('busy')];
        } catch (RateLimitedException) {
            return ['error' => self::text('provider_limited')];
        } catch (InsufficientCreditsException) {
            return ['error' => self::text('provider_credits')];
        } catch (MediaFailure $error) {
            return ['error' => self::text(match ($error->reason) {
                'image_edit_queue_configuration', 'image_edit_queue_authorizer' => 'queue_configuration',
                'image_edit_queue_denied' => 'unavailable',
                'image_edit_busy' => 'busy',
                default => 'failed',
            })];
        } catch (Throwable) {
            // Provider exception messages can contain input text or request details.
            return ['error' => self::text('failed')];
        }
    }

    /** @param array<string, mixed> $sourceArguments
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     */
    private function poll(array $sourceArguments, array $request): array
    {
        $this->keepWorkspaceMounted();
        if (! $this->queueImageEdits || ! is_string($request['workspace'] ?? null)
            || ! is_string($request['task'] ?? null) || ! preg_match('/^[a-zA-Z0-9-]{16,64}$/D', $request['task'])) {
            return ['error' => self::text('unavailable')];
        }
        try {
            if ($this->resolveSource($sourceArguments) === null) {
                return ['error' => self::text('unavailable')];
            }
            $status = app(QueuedImageEdits::class)->status($request['workspace'], $this->scope($sourceArguments), $request['task']);
            if (is_string($status['errorKey'] ?? null)) {
                return ['error' => self::text($status['errorKey'])];
            }

            return $status;
        } catch (Throwable) {
            return ['error' => self::text('unavailable')];
        }
    }

    /** @param array<string, mixed> $sourceArguments
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     */
    private function admitReferences(array $sourceArguments, array $request, mixed $references): array
    {
        $this->keepWorkspaceMounted();
        $model = $request['model'] ?? null;
        $profiles = $this->availableModels();
        if (! is_string($model) || ! isset($profiles[$model]) || ! is_array($references)
            || count($references) > $profiles[$model]->maxReferences) {
            return ['error' => str_replace(':max', (string) (is_string($model) && isset($profiles[$model]) ? $profiles[$model]->maxReferences : 0), self::text('reference_limit'))];
        }
        $bytes = 0;
        try {
            if (! is_string($request['workspace'] ?? null) || $this->resolveSource($sourceArguments) === null) {
                return ['error' => self::text('unavailable')];
            }
            app(ImageEditSessionStore::class)->assertOpen($request['workspace'], $this->scope($sourceArguments));
            foreach ($references as $reference) {
                if (! $reference instanceof TemporaryUploadedFile || ! $reference->exists()
                    || $reference->getSize() > ImageEditCandidate::MAX_BYTES) {
                    return ['error' => str_replace(':max', (string) $profiles[$model]->maxReferences, self::text('reference_limit'))];
                }
                $bytes += $reference->getSize();
                if ($bytes > 32 * 1024 * 1024) {
                    return ['error' => self::text('reference_total')];
                }
                ImageEditInput::read($reference->readStream(), $reference->getClientOriginalName());
            }

            return ['admitted' => true];
        } catch (Throwable) {
            return ['error' => self::text('reference_failed')];
        }
    }

    /** @param array<string, mixed> $sourceArguments
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     */
    private function apply(array $sourceArguments, array $request): array
    {
        $this->keepWorkspaceMounted();
        if ($this->acceptImageCandidate === null || ! is_string($request['token'] ?? null) || ! is_string($request['workspace'] ?? null)) {
            return ['error' => self::text('apply_failed')];
        }
        try {
            if ($this->resolveSource($sourceArguments) === null) {
                return ['error' => self::text('apply_failed')];
            }
            app(ImageEditSessionStore::class)->accept($request['workspace'], $this->scope($sourceArguments), $request['token'],
                fn (TemporaryUploadedFile $file) => $this->evaluate($this->acceptImageCandidate, ['arguments' => $sourceArguments, 'file' => $file]),
                $this->admitImageCandidate === null ? null : fn (TemporaryUploadedFile $file) => $this->evaluate($this->admitImageCandidate, ['arguments' => $sourceArguments, 'file' => $file]));

            return ['applied' => true];
        } catch (ValidationException $error) {
            return ['error' => $error->validator->errors()->first() ?: self::text('apply_failed')];
        } catch (MediaFailure|DecryptException) {
            return ['error' => self::text('apply_failed')];
        } catch (Throwable) {
            return ['error' => self::text('apply_failed')];
        }
    }

    /** @param array<string, mixed> $sourceArguments
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     */
    private function discard(array $sourceArguments, array $request): array
    {
        $this->keepWorkspaceMounted();
        try {
            if (is_string($request['workspace'] ?? null)) {
                app(ImageEditSessionStore::class)->discard($request['workspace'], $this->scope($sourceArguments));
            }

            return ['discarded' => true];
        } catch (Throwable) {
            return ['discarded' => false];
        }
    }

    /** @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function scope(array $arguments): array
    {
        $livewire = $this->getLivewire();
        if (! $livewire instanceof LivewireComponent) {
            throw new MediaFailure('image_edit_workspace_invalid', 'An editing workspace requires a Livewire owner.');
        }

        return ['session' => request()->session()->getId(), 'actor' => auth()->guard()->id(), 'livewire' => $livewire->getId(),
            'action' => $this->getName(), 'arguments' => $arguments,
            'resource' => $this->workspaceScope !== null ? $this->evaluate($this->workspaceScope, ['arguments' => $arguments]) : null];
    }

    private function keepWorkspaceMounted(): void
    {
        $livewire = $this->getLivewire();
        if ($livewire instanceof LivewireComponent) {
            $livewire->skipRender();
            if (class_exists(PartialsComponentHook::class)) {
                app(PartialsComponentHook::class)->skipPartialRender($livewire);
            }
        }
    }

    private static function text(string $key): string
    {
        return Translations::get('filament-flex-fields::ai-image-editor.'.$key);
    }
}
