<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Filament\Forms\Components\Concerns\FlexFileUpload;

use Bjanczak\FilamentFlexFields\Filament\Actions\EditImageWithAiAction;
use Bjanczak\FilamentFlexFields\Filament\Forms\Components\FlexFileUpload;
use Bjanczak\FilamentFlexFields\Filament\Forms\Components\Spatie\FlexSpatieMediaLibraryFileUpload;
use Bjanczak\FilamentFlexFields\Support\FileUpload\Media\DiskUploadBridge;
use Bjanczak\FilamentFlexFields\Support\FileUpload\Media\Lifecycle\UploadRecordLifecycle;
use Bjanczak\FilamentFlexFields\Support\FileUpload\Media\UploadAdmission;
use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaFailure;
use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\ImageEditCandidate;
use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\ImageEditCandidateStore;
use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\ImageEditInput;
use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\ImageEditPreview;
use Bjanczak\FilamentFlexFields\Support\Media\Spatie\SpatieUploadBridge;
use Closure;
use Filament\Facades\Filament;
use Filament\Forms\Components\BaseFileUpload;
use Filament\Support\Components\Attributes\ExposedLivewireMethod;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Livewire\Attributes\Renderless;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/** @mixin BaseFileUpload */
trait FlexFileUploadImageEditor
{
    protected ?Closure $configureAiImageEditor = null;

    protected ?Closure $resolveAiImageRevision = null;

    /** Configure the optional editor and its application-owned generation handler. */
    public function aiImageEditor(?Closure $configure = null): static
    {
        if ($this->configureAiImageEditor === null) {
            $this->registerActions([fn (): EditImageWithAiAction => $this->makeAiImageEditorAction()]);
        }
        $this->configureAiImageEditor = $configure ?? static fn (EditImageWithAiAction $action): EditImageWithAiAction => $action;

        return $this;
    }

    public function hasAiImageEditor(): bool
    {
        if ($this->configureAiImageEditor === null || $this->isDisabled()) {
            return false;
        }
        $action = EditImageWithAiAction::make();
        $this->evaluate($this->configureAiImageEditor, ['action' => $action]);

        return $action->availableModels() !== [];
    }

    /** Resolve a fresh application-owned revision for the selected image on each request. */
    public function aiImageRevisionUsing(Closure $resolve): static
    {
        $this->resolveAiImageRevision = $resolve;

        return $this;
    }

    private function makeAiImageEditorAction(): EditImageWithAiAction
    {
        $action = EditImageWithAiAction::make();
        $this->evaluate($this->configureAiImageEditor, ['action' => $action]);

        return $action
            ->visible(fn (): bool => $this->hasAiImageEditor())
            ->sourceUsing(function (array $arguments): ?ImageEditPreview {
                $key = $arguments['fileKey'] ?? null;
                if (! $this->hasAiImageEditor() || ! is_string($key) || strlen($key) > 128) {
                    return null;
                }

                try {
                    $source = $this->resolveFileViewerItem($key, original: true);
                } catch (MediaFailure) {
                    return null;
                }

                return $source === null ? null : new ImageEditPreview($source['name'], $source['url']);
            })
            ->workspaceScopeUsing(fn (array $arguments): array => $this->aiImageDraftScope($arguments['fileKey']))
            ->sourceImageUsing(function (array $arguments): ImageEditCandidate {
                $key = $arguments['fileKey'];
                $this->aiImageDraftScope($key);
                $file = $this->getRawState()[$key];
                if ($file instanceof TemporaryUploadedFile) {
                    return ImageEditInput::read($file->readStream(), $file->getClientOriginalName());
                }
                $source = $this->resolveFileViewerItem($key, original: true);
                $stream = $this instanceof FlexSpatieMediaLibraryFileUpload
                    ? app(SpatieUploadBridge::class)->readOriginal($this, $file)
                    : app(DiskUploadBridge::class)->readOriginal($this, $file);

                return ImageEditInput::read($stream, $source['name'] ?? basename($file));
            })
            ->admitUsing(function (TemporaryUploadedFile $file): void {
                app(UploadAdmission::class)->validate($this, $file);
            })
            ->acceptUsing(function (array $arguments, TemporaryUploadedFile $file): void {
                $key = $arguments['fileKey'];
                $this->aiImageDraftScope($key);
                $old = $this->getRawState()[$key];
                $newKey = (string) Str::uuid();
                $metadata = $this->hasFileMetadataEditor() ? $this->readFileEditorialMetadata($key) : null;
                $this->replaceImageDraft($file, $newKey, $key, $old, $metadata);
            });
    }

    /** @return array<string, mixed> */
    private function aiImageDraftScope(string $key): array
    {
        $file = ($this->getRawState() ?? [])[$key] ?? null;
        if (! $this->hasAiImageEditor() || (! $file instanceof TemporaryUploadedFile && ! is_string($file))) {
            throw new MediaFailure('image_edit_source_changed', 'The source image no longer belongs to this field.');
        }

        $record = $this->getRecord();
        $tenant = Filament::getTenant();
        $panel = Filament::getCurrentPanel();
        $revision = null;
        if ($this->resolveAiImageRevision !== null) {
            $revision = $this->evaluate($this->resolveAiImageRevision, ['fileKey' => $key, 'file' => $file]);
            if (! is_string($revision) || $revision === '' || strlen($revision) > 512) {
                throw new MediaFailure('image_edit_source_changed', 'The current image revision is unavailable.');
            }
        }

        $scope = [
            'session' => request()->session()->getId(),
            'actor' => auth()->guard($panel?->getAuthGuard())->id(),
            'panel' => $panel?->getId(),
            'tenant' => [$tenant?->getMorphClass(), $tenant?->getKey()],
            'record' => $record instanceof Model ? [$record->getMorphClass(), $record->getKey()] : null,
            'livewire' => $this->getLivewire()->getId(),
            'field' => $this->getStatePath(),
            'key' => $key,
            'source' => $file instanceof TemporaryUploadedFile ? ['temporary', $file->getFilename()] : ['stored', $file],
        ];

        if ($revision !== null) {
            $scope['revision'] = $revision;
        }

        return $scope;
    }

    private function imageEditorFile(string $fileKey): TemporaryUploadedFile|string
    {
        if (! $this->canReplaceImageDraft()) {
            throw new MediaFailure('denied', 'Image editing is disabled.');
        }
        $file = ($this->getRawState() ?? [])[$fileKey] ?? null;
        if (! $file instanceof TemporaryUploadedFile && ! is_string($file)) {
            throw new MediaFailure('file_missing', 'The image no longer belongs to this field.');
        }
        if (is_string($file)) {
            // The bridge proves record/collection ownership and URL policy.
            $this->resolveStoredImageSource($file);
        } elseif (! str_starts_with((string) $file->getMimeType(), 'image/')) {
            throw new MediaFailure('image_type_unsupported', 'The editor requires an image.');
        }

        return $file;
    }

    private function canReplaceImageDraft(): bool
    {
        return ! $this->isDisabled() && ($this->hasImageEditor() || ($this->isAvatar() && ! $this->isMultiple()));
    }

    /** Resolve fresh signed ORIGINAL bytes only when the editor is opened.
     * @return array{name: string, type: string, url: string}
     */
    #[ExposedLivewireMethod]
    #[Renderless]
    public function getImageEditorSource(string $fileKey): array
    {
        if ($this->isDisabled() || ! $this->hasImageEditor()) {
            throw new MediaFailure('denied', 'Image editing is disabled.');
        }
        $file = ($this->getRawState() ?? [])[$fileKey] ?? null;
        if ($file instanceof TemporaryUploadedFile && str_starts_with($file->getFilename(), ImageEditCandidateStore::FILENAME_PREFIX)) {
            $source = $this->resolveFileViewerItem($fileKey, original: true);
            if ($source !== null) {
                return ['name' => $source['name'], 'type' => $source['type'], 'url' => $source['url']];
            }
        }
        if (! is_string($file)) {
            throw new MediaFailure('file_missing', 'The stored image no longer belongs to this field.');
        }

        return $this->resolveStoredImageSource($file);
    }

    /** @return array{name: string, type: string, url: string} */
    protected function resolveStoredImageSource(string $file): array
    {
        $snapshot = clone $this;
        $snapshot->openable();
        if ($snapshot instanceof FlexSpatieMediaLibraryFileUpload) {
            $payload = app(SpatieUploadBridge::class)->payload($snapshot, $file);
        } elseif ($snapshot instanceof FlexFileUpload) {
            $payload = app(DiskUploadBridge::class)->payload($snapshot, $file, $this->getStoredFileNames());
        } else {
            throw new MediaFailure('adapter_state_incompatible', 'This field has no image source adapter.');
        }
        if (! is_array($payload) || ! str_starts_with($payload['type'], 'image/') || ! is_string($payload['openableUrl'])) {
            throw new MediaFailure('image_source_unavailable', 'The original image is unavailable.');
        }

        return ['name' => $payload['name'], 'type' => $payload['type'], 'url' => $payload['openableUrl']];
    }

    /** Capture owned draft values without removing the selected original.
     * @return array{fileKey: string, isStored: bool, editorial: array<string, mixed>|null}
     */
    #[ExposedLivewireMethod]
    #[Renderless]
    public function captureImageEditorFile(string $fileKey): array
    {
        $file = $this->imageEditorFile($fileKey);

        return ['fileKey' => $fileKey, 'isStored' => is_string($file), 'editorial' => $this->hasFileMetadataEditor() ? $this->readFileEditorialMetadata($fileKey) : null];
    }

    /** Replace the draft association only after the new image has uploaded.
     * @param  array<string, mixed>|null  $metadata
     */
    #[ExposedLivewireMethod]
    #[Renderless]
    public function completeImageEditorReplacement(string $fileKey, string $replacedKey, ?array $metadata = null): void
    {
        $new = $this->imageEditorFile($fileKey);
        if (! $new instanceof TemporaryUploadedFile || $fileKey === $replacedKey) {
            throw new MediaFailure('denied', 'An editor replacement requires a new owned temporary image.');
        }
        $files = $this->getRawState() ?? [];
        if (! array_key_exists($replacedKey, $files)) {
            return; // An uncertain response can safely repeat an already completed swap.
        }
        $this->replaceImageDraft($new, $fileKey, $replacedKey, $this->imageEditorFile($replacedKey), $metadata);
    }

    /** @param array<string, mixed>|null $metadata */
    private function replaceImageDraft(TemporaryUploadedFile $new, string $fileKey, string $replacedKey, TemporaryUploadedFile|string $old, ?array $metadata): void
    {
        if ($metadata !== null) {
            $this->storeImageEditorMetadata($fileKey, $metadata);
        }
        $files = $this->getRawState() ?? [];
        $ordered = [];
        foreach ($files as $key => $file) {
            if ($key === $replacedKey) {
                $ordered[$fileKey] = $this->imageEditorReplacementValue($new, $old);
            } elseif ($key !== $fileKey) {
                $ordered[$key] = $file;
            }
        }
        if (is_string($old)) {
            $this->removeStoredFileName($old);
        }
        // Original bytes remain owned by after-save acceptance/rollback or
        // Livewire temporary retention. Only the draft association changes.
        $this->rawState($ordered);
        $this->callAfterStateUpdated();
    }

    protected function imageEditorReplacementValue(TemporaryUploadedFile $new, TemporaryUploadedFile|string $old): TemporaryUploadedFile|string
    {
        return $new;
    }

    /** Reconcile a lost completion response without deleting an accepted replacement.
     * Returns true when the swap already completed; otherwise removes only the
     * unaccepted temporary association. Temporary bytes follow Livewire retention.
     */
    #[ExposedLivewireMethod]
    #[Renderless]
    public function reconcileImageEditorReplacement(string $fileKey, string $replacedKey): bool
    {
        if (! $this->canReplaceImageDraft() || $fileKey === $replacedKey) {
            throw new MediaFailure('denied', 'Image replacement reconciliation is disabled.');
        }
        $files = $this->getRawState() ?? [];
        if (! array_key_exists($fileKey, $files)) {
            return false;
        }
        $new = $this->imageEditorFile($fileKey);
        if (! array_key_exists($replacedKey, $files)) {
            return true;
        }
        $this->imageEditorFile($replacedKey);
        if (! $new instanceof TemporaryUploadedFile) {
            throw new MediaFailure('denied', 'Only an unaccepted temporary replacement can be discarded.');
        }
        unset($files[$fileKey]);
        $this->rawState($files);
        if ($this->hasFileMetadataEditor()) {
            $path = $this->getFileMetadataStatePath();
            $all = ($this->getGetCallback())($path) ?? [];
            if (is_array($all)) {
                unset($all[$fileKey]);
                ($this->getSetCallback())($path, $all);
            }
        }
        $this->callAfterStateUpdated();

        return false;
    }

    /** Carry configured editorial values into a newly uploaded, owned image.
     * Missing required values remain draft values; final form validation applies.
     *
     * @param  array<string, mixed>  $metadata
     */
    #[ExposedLivewireMethod]
    #[Renderless]
    public function inheritImageEditorMetadata(string $fileKey, array $metadata): void
    {
        $file = $this->imageEditorFile($fileKey);
        if (! $this->hasFileMetadataEditor() || ! $file instanceof TemporaryUploadedFile) {
            throw new MediaFailure('denied', 'Editorial inheritance requires an owned temporary image.');
        }
        $this->storeImageEditorMetadata($fileKey, $metadata);
    }

    /** @param array<string, mixed> $metadata */
    private function storeImageEditorMetadata(string $fileKey, array $metadata): void
    {
        if (! $this->hasFileMetadataEditor()) {
            throw new MediaFailure('denied', 'Editorial inheritance is disabled.');
        }
        $metadata = $this->validateFileEditorialMetadata($metadata, false);
        $path = $this->getFileMetadataStatePath();
        $all = ($this->getGetCallback())($path) ?? [];
        $all = is_array($all) ? $all : [];
        $all[$fileKey] = $metadata;
        ($this->getSetCallback())($path, $all);
        app(UploadRecordLifecycle::class)->track($this);
    }
}
