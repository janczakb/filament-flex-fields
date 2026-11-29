<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Filament\Forms\Components\Concerns;

use Bjanczak\FilamentFlexFields\Enums\FileUploadSource;
use Bjanczak\FilamentFlexFields\Support\FileUpload\FileUploadImportConstraints;
use Bjanczak\FilamentFlexFields\Support\FileUpload\FileUploadImportException;
use Bjanczak\FilamentFlexFields\Support\FileUpload\FileUploadRemoteImporter;
use Bjanczak\FilamentFlexFields\Support\FileUpload\Media\UploadAdmission;
use Closure;
use Filament\Actions\Action;
use LogicException;
use Filament\Forms\Components\BaseFileUpload;
use Filament\Support\Components\Attributes\ExposedLivewireMethod;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Renderless;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Optional upload source tabs (file, URL, webcam) for {@see BaseFileUpload} flex fields.
 *
 * @mixin BaseFileUpload
 */
trait HasFlexFileUploadSources
{
    /** @var list<string> */
    protected array $uploadSourceActionNames = [];

    protected bool|Closure $fileUploadSourceEnabled = true;

    protected string|Closure|null $fileUploadSourceLabel = null;

    public function fileUploadSourceLabel(string|Closure|null $label): static
    {
        $this->fileUploadSourceLabel = $label;

        return $this;
    }

    public function getFileUploadSourceLabel(): string
    {
        return $this->evaluate($this->fileUploadSourceLabel)
            ?? __('filament-flex-fields::default.file_upload.visual.select');
    }

    /**
     * Add optional library/provider actions alongside the native file upload button.
     *
     * @param array<array-key, Action> $actions
     */
    public function sourceActions(array $actions): static
    {
        foreach ($actions as $action) {
            $name = $action instanceof Action ? $action->getName() : null;
            if ($name === null || $name === '' || in_array($name, $this->uploadSourceActionNames, true)) {
                throw new LogicException('Upload source actions require unique Filament Action names.');
            }
            $this->uploadSourceActionNames[] = $name;
            $this->registerActions([$action]);
        }

        return $this;
    }

    /** @return list<Action> */
    public function getUploadSourceActions(): array
    {
        return array_values(array_filter(array_map(
            fn (string $name): ?Action => $this->getAction($name),
            $this->uploadSourceActionNames,
        ), fn (?Action $action): bool => $action !== null && $action->isVisible()));
    }

    public function fileUploadSourceEnabled(bool|Closure $enabled = true): static
    {
        $this->fileUploadSourceEnabled = $enabled;

        return $this;
    }

    public function isFileUploadSourceEnabled(): bool
    {
        return ! $this->isDisabled() && (bool) $this->evaluate($this->fileUploadSourceEnabled);
    }



    protected bool|Closure $flexAllowUrlUpload = false;

    protected bool|Closure $flexAllowWebcamUpload = false;

    protected string|Closure $flexUploadSourceTabsVariant = 'default';

    protected string|Closure|null $flexUploadSourceTabsColor = null;

    /**
     * @var array<string, string|Closure>|Closure|null
     */
    protected array|Closure|null $flexUploadSourceTabLabels = null;

    public function allowUrlUpload(bool|Closure $condition = true): static
    {
        $this->flexAllowUrlUpload = $condition;

        return $this;
    }

    public function allowWebcamUpload(bool|Closure $condition = true): static
    {
        $this->flexAllowWebcamUpload = $condition;

        return $this;
    }

    public function uploadSourceTabsVariant(string|Closure $variant): static
    {
        $this->flexUploadSourceTabsVariant = $variant;

        return $this;
    }

    public function uploadSourceTabsColor(string|Closure|null $color): static
    {
        $this->flexUploadSourceTabsColor = $color;

        return $this;
    }

    /**
     * @param  array<string, string|Closure>  $labels
     */
    public function uploadSourceTabLabels(array|Closure $labels): static
    {
        $this->flexUploadSourceTabLabels = $labels;

        return $this;
    }

    public function shouldAllowUrlUpload(): bool
    {
        return (bool) $this->evaluate($this->flexAllowUrlUpload);
    }

    public function shouldAllowWebcamUpload(): bool
    {
        if (! (bool) $this->evaluate($this->flexAllowWebcamUpload)) {
            return false;
        }

        return $this->supportsWebcamCapture();
    }

    public function hasUploadSourceTabs(): bool
    {
        return $this->shouldAllowUrlUpload() || $this->shouldAllowWebcamUpload();
    }

    public function getUploadSourceTabsVariant(): string
    {
        $variant = (string) $this->evaluate($this->flexUploadSourceTabsVariant);

        if (! in_array($variant, ['default', 'ghost'], true)) {
            throw new InvalidArgumentException("Invalid upload source tabs variant [{$variant}].");
        }

        return $variant;
    }

    public function getUploadSourceTabsColor(): ?string
    {
        $color = $this->evaluate($this->flexUploadSourceTabsColor);

        return filled($color) ? (string) $color : null;
    }

    /**
     * @return list<FileUploadSource>
     */
    public function getEnabledUploadSources(): array
    {
        if (! $this->hasUploadSourceTabs()) {
            return [FileUploadSource::File];
        }

        $sources = [FileUploadSource::File];

        if ($this->shouldAllowUrlUpload()) {
            $sources[] = FileUploadSource::Url;
        }

        if ($this->shouldAllowWebcamUpload()) {
            $sources[] = FileUploadSource::Webcam;
        }

        return $sources;
    }

    /**
     * @return list<string>
     */
    public function getUploadSourceTabKeys(): array
    {
        return array_map(
            static fn (FileUploadSource $source): string => $source->value,
            $this->getEnabledUploadSources(),
        );
    }

    public function getUploadSourceTabLabel(FileUploadSource $source): string
    {
        $labels = $this->evaluate($this->flexUploadSourceTabLabels);

        if (is_array($labels) && filled($labels[$source->value] ?? null)) {
            return (string) $this->evaluate($labels[$source->value]);
        }

        return match ($source) {
            FileUploadSource::File => $this->translateUploadSourceTab('file'),
            FileUploadSource::Url => $this->translateUploadSourceTab('url'),
            FileUploadSource::Webcam => $this->translateUploadSourceTab('webcam'),
        };
    }

    public function getUploadSourceTabIcon(FileUploadSource $source): string
    {
        return match ($source) {
            FileUploadSource::File => 'hugeicons-upload-01',
            FileUploadSource::Url => 'hugeicons-link-01',
            FileUploadSource::Webcam => 'hugeicons-camera-smile-02',
        };
    }

    public function supportsWebcamCapture(): bool
    {
        $accepted = $this->getAcceptedFileTypes();

        if ($accepted === null || $accepted === []) {
            return true;
        }

        foreach ($accepted as $mimeType) {
            if ($mimeType === 'image/*' || str_starts_with(strtolower($mimeType), 'image/')) {
                return true;
            }
        }

        return false;
    }

    public function acceptsOnlyImages(): bool
    {
        $accepted = $this->getAcceptedFileTypes();

        if ($accepted === null || $accepted === []) {
            return false;
        }

        foreach ($accepted as $mimeType) {
            $mimeType = strtolower($mimeType);

            if ($mimeType !== 'image/*' && ! str_starts_with($mimeType, 'image/')) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<array{name: string, size: int, type: string, url: string, openableUrl?: string, downloadableUrl?: string} | null> | null
     */
    #[ExposedLivewireMethod]
    #[Renderless]
    public function getUploadedFiles(): ?array
    {
        $urls = parent::getUploadedFiles() ?? [];

        foreach ($this->getRawState() ?? [] as $fileKey => $file) {
            if (! $file instanceof TemporaryUploadedFile) {
                continue;
            }

            if (($urls[$fileKey] ?? null) !== null) {
                continue;
            }

            $urls[$fileKey] = $this->formatTemporaryUploadedFileForClient($file);
        }

        return $urls;
    }

    /**
     * @return array{name: string, type: string, previewUrl: string, stagingFilename: string}
     */
    #[ExposedLivewireMethod]
    #[Renderless]
    public function importUploadedFileFromUrl(string $url): array
    {
        if ($this->isDisabled() || ! $this->shouldAllowUrlUpload()) {
            throw ValidationException::withMessages([
                $this->flexFileUploadValidationKey() => __('filament-flex-fields::default.file_upload.sources.url_disabled'),
            ]);
        }

        $url = trim($url);

        if ($url === '') {
            throw ValidationException::withMessages([
                $this->flexFileUploadValidationKey() => __('filament-flex-fields::default.file_upload.sources.url_required'),
            ]);
        }

        try {
            $importer = app(FileUploadRemoteImporter::class);
            $file = $importer->importFromUrl($url, $this->buildFileUploadImportConstraints());
        } catch (FileUploadImportException $exception) {
            throw ValidationException::withMessages([
                $this->flexFileUploadValidationKey() => $exception->getMessage(),
            ]);
        }

        try {
            // Validate inspected bytes with the same native per-file rules as local uploads.
            app(UploadAdmission::class)->validate($this, $file);

            return $this->formatAlternateSourceStagingPayload($file);
        } catch (\Throwable $error) {
            rescue(fn () => app(FileUploadRemoteImporter::class)->discardStagedFile($file), report: false);

            throw $error;
        }
    }

    #[ExposedLivewireMethod]
    #[Renderless]
    public function commitAlternateSourceStagingUpload(string $stagingFilename): void
    {
        if (blank($stagingFilename)) {
            throw ValidationException::withMessages([
                $this->flexFileUploadValidationKey() => __('filament-flex-fields::default.file_upload.sources.url_sync_failed'),
            ]);
        }

        $file = TemporaryUploadedFile::createFromLivewire($stagingFilename);

        // Revalidate at commit; a request must not bypass rules by submitting a staging name.
        app(UploadAdmission::class)->validate($this, $file);
        $this->mergeTemporaryUpload($file);
    }

    #[ExposedLivewireMethod]
    #[Renderless]
    public function discardAlternateSourceStagingUpload(string $stagingFilename): void
    {
        if (blank($stagingFilename)) {
            return;
        }

        $file = TemporaryUploadedFile::createFromLivewire($stagingFilename);

        rescue(fn () => app(FileUploadRemoteImporter::class)->discardStagedFile($file), report: false);
    }

    /**
     * @return array{name: string, type: string, previewUrl: string, stagingFilename: string}
     */
    protected function formatAlternateSourceStagingPayload(TemporaryUploadedFile $file): array
    {
        $originalName = $file->getClientOriginalName();
        $name = filled($originalName) && mb_check_encoding($originalName, 'UTF-8')
            ? $originalName
            : $file->getFilename();

        return [
            'name' => $name,
            'type' => $file->getMimeType(),
            'previewUrl' => $this->resolveTemporaryUploadedFilePreviewUrl($file),
            'stagingFilename' => $file->getFilename(),
        ];
    }

    /**
     * @return array{name: string, size: int, type: string, url: string}
     */
    protected function formatTemporaryUploadedFileForClient(TemporaryUploadedFile $file): array
    {
        $originalName = $file->getClientOriginalName();
        $name = filled($originalName) && mb_check_encoding($originalName, 'UTF-8')
            ? $originalName
            : $file->getFilename();

        return [
            'name' => $name,
            'size' => $file->getSize(),
            'type' => $file->getMimeType(),
            'url' => $this->resolveTemporaryUploadedFilePreviewUrl($file),
        ];
    }

    protected function resolveTemporaryUploadedFilePreviewUrl(TemporaryUploadedFile $file): string
    {
        if ($file->isPreviewable()) {
            return $file->temporaryUrl();
        }

        return URL::temporarySignedRoute(
            'livewire.preview-file',
            now()->addMinutes(30)->endOfHour(),
            ['filename' => $file->getFilename()],
            absolute: false,
        );
    }

    protected function buildFileUploadImportConstraints(): FileUploadImportConstraints
    {
        $accepted = $this->getAcceptedFileTypes();

        return new FileUploadImportConstraints(
            acceptedMimeTypes: is_array($accepted) ? array_values($accepted) : null,
            allowedExtensions: $this->getAllowedExtensions(),
            maxSizeKb: $this->getMaxSize(),
            rejectExecutables: $this->shouldRejectExecutableFiles(),
            imagesOnly: $this->acceptsOnlyImages(),
        );
    }

    protected function mergeTemporaryUpload(TemporaryUploadedFile $file): void
    {
        if ($this->isDisabled()) {
            throw ValidationException::withMessages([
                $this->flexFileUploadValidationKey() => __('filament-flex-fields::default.file_upload.sources.disabled'),
            ]);
        }

        $fileKey = (string) Str::uuid();

        if ($this->isMultiple()) {
            $state = is_array($this->getState()) ? $this->getState() : [];
            $maxFiles = $this->getMaxFiles();

            if ($maxFiles !== null && count($state) >= $maxFiles) {
                throw ValidationException::withMessages([
                    $this->flexFileUploadValidationKey() => __('filament-flex-fields::default.file_upload.sources.max_files_reached'),
                ]);
            }

            $state[$fileKey] = $file;
            $this->state($state);

            return;
        }

        $this->state([$fileKey => $file]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getUploadSourceAlpineConfiguration(): array
    {
        return [
            'hasUploadSourceTabs' => $this->hasUploadSourceTabs(),
            'uploadSourceTabKeys' => $this->getUploadSourceTabKeys(),
            'defaultUploadSource' => FileUploadSource::File->value,
            'allowUrlUpload' => $this->shouldAllowUrlUpload(),
            'allowWebcamUpload' => $this->shouldAllowWebcamUpload(),
            'uploadSourceTabsVariant' => $this->getUploadSourceTabsVariant(),
            'uploadSourceTabsColor' => $this->getUploadSourceTabsColor(),
            'schemaComponentKey' => $this->getKey(),
            'statePath' => $this->getStatePath(),
            'isMultiple' => $this->isMultiple(),
            'isPreviewable' => $this->isPreviewable(),
            'shouldAppendFiles' => $this->shouldAppendFiles(),
            'isDisabled' => $this->isDisabled(),
            'uploadingMessage' => $this->getUploadingMessage(),
            'webcamFacingMode' => $this->isAvatar() ? 'user' : 'environment',
            'cameraMaxPixels' => min($this->getImageLimits()->sourcePixels, $this->getImageLimits()->outputPixels, intdiv($this->getImageLimits()->workingBytes, 32)),
            'webcamModalId' => 'fff-webcam-upload-'.$this->getId(),
            'labels' => [
                'cameraControls' => __('filament-flex-fields::default.file_upload.sources.webcam_controls'),
                'urlPlaceholder' => __('filament-flex-fields::default.file_upload.sources.url_placeholder'),
                'urlOpen' => __('filament-flex-fields::default.file_upload.sources.url_open'),
                'urlImport' => __('filament-flex-fields::default.file_upload.sources.url_import'),
                'urlImporting' => __('filament-flex-fields::default.file_upload.sources.url_importing'),
                'urlRequired' => __('filament-flex-fields::default.file_upload.sources.url_required'),
                'urlFetchFailed' => __('filament-flex-fields::default.file_upload.sources.url_fetch_failed'),
                'urlSyncFailed' => __('filament-flex-fields::default.file_upload.sources.url_sync_failed'),
                'webcamCapture' => __('filament-flex-fields::default.file_upload.sources.webcam_capture'),
                'webcamStarting' => __('filament-flex-fields::default.file_upload.sources.webcam_starting'),
                'webcamUnavailable' => __('filament-flex-fields::default.file_upload.sources.webcam_unavailable'),
                'webcamCaptureFailed' => __('filament-flex-fields::default.file_upload.sources.webcam_capture_failed'),
                'webcamPermissionDenied' => __('filament-flex-fields::default.file_upload.sources.webcam_permission_denied'),
                'webcamFlipCamera' => __('filament-flex-fields::default.file_upload.sources.webcam_flip_camera'),
                'webcamFlashOn' => __('filament-flex-fields::default.file_upload.sources.webcam_flash_on'),
                'webcamFlashOff' => __('filament-flex-fields::default.file_upload.sources.webcam_flash_off'),
                'webcamOpen' => __('filament-flex-fields::default.file_upload.sources.webcam_open'),
                'webcamOpenAction' => __('filament-flex-fields::default.file_upload.sources.webcam_open_action'),
                'webcamRetake' => __('filament-flex-fields::default.file_upload.sources.webcam_retake'),
                'webcamConfirm' => __('filament-flex-fields::default.file_upload.sources.webcam_confirm'),
                'webcamConfirming' => __('filament-flex-fields::default.file_upload.sources.webcam_confirming'),
                'webcamRemove' => __('filament-flex-fields::default.file_upload.sources.webcam_remove'),
            ],
        ];
    }

    protected function flexFileUploadValidationKey(): string
    {
        $statePath = $this->getStatePath();

        return filled($statePath) ? $statePath : $this->getName();
    }

    protected function translateUploadSourceTab(string $key): string
    {
        $translated = __('filament-flex-fields::default.file_upload.sources.tabs.'.$key);

        return is_string($translated) ? $translated : $key;
    }
}
