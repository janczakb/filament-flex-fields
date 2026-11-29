<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Filament\Actions;

use Bjanczak\FilamentFlexFields\Support\Media\Annotations\CanvasAssets;
use Bjanczak\FilamentFlexFields\Support\Media\Annotations\ImageAnnotationProfile;
use Bjanczak\FilamentFlexFields\Support\Media\Annotations\ImageAnnotationSource;
use Bjanczak\FilamentFlexFields\Support\Media\Annotations\ImageAnnotationStore;
use Bjanczak\FilamentFlexFields\Support\Media\Annotations\PdfAnnotationPageMap;
use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaFailure;
use Bjanczak\FilamentFlexFields\Support\Translations;
use Closure;
use Filament\Schemas\Components\View;
use Filament\Support\Enums\Width;
use Filament\Support\Livewire\Partials\PartialsComponentHook;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use InvalidArgumentException;
use Livewire\Component;
use Throwable;

class ImageAnnotationsAction extends Action
{
    private ?Closure $annotationSource = null;

    private ImageAnnotationProfile|Closure|null $annotationProfile = null;

    private ?string $annotationConnection = null;

    private ?Closure $replacePdfUsing = null;

    private int $pdfEditorMaxBytes = 5242880;

    private bool $preservePdfAnnotations = false;

    public static function getDefaultName(): ?string
    {
        return 'annotateImage';
    }

    /** Resolve and authorize the current image version and writable layer on each request. */
    public function sourceUsing(Closure $source): static
    {
        $this->annotationSource = $source;

        return $this;
    }

    public function profile(ImageAnnotationProfile|Closure $profile): static
    {
        $this->annotationProfile = $profile;

        return $this;
    }

    public function connection(?string $connection): static
    {
        $this->annotationConnection = $connection;

        return $this;
    }

    /**
     * The callback receives the authorized source, replacement PDF bytes and action arguments.
     * It must compare the current revision and replace atomically, then return true.
     */
    public function pdfDocumentEditor(Closure $replaceUsing, int $maxBytes = 5242880, bool $preserveAnnotations = false): static
    {
        if ($maxBytes < 1 || $maxBytes > 10485760) {
            throw new InvalidArgumentException('The PDF editor limit must be between 1 byte and 10 MiB.');
        }

        $this->replacePdfUsing = $replaceUsing;
        $this->pdfEditorMaxBytes = $maxBytes;
        $this->preservePdfAnnotations = $preserveAnnotations;

        return $this;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(fn (): string => self::text('open'))
            ->icon('hugeicons-pencil-edit-02')
            ->modalWidth(Width::Screen)
            ->modalHeading('')
            ->modalAutofocus(false)
            ->extraModalWindowAttributes([
                'class' => 'fff-annotations-window',
                'data-fff-loading-presentation' => 'spinner',
                'aria-label' => self::text('open'),
            ])
            ->modalCloseButton(false)
            ->closeModalByClickingAway(false)
            ->closeModalByEscaping(false)
            ->modalSubmitAction(false)
            ->modalCancelAction(false)
            ->schema(fn (array $arguments): array => [$this->workspace($arguments)]);
    }

    /** @param array<string, mixed> $arguments */
    private function workspace(array $arguments): View
    {
        $sourceArguments = $arguments;

        return View::make('filament-flex-fields::media.image-annotations')->key('imageAnnotationsWorkspace')->columnSpanFull()
            ->viewData(fn (): array => ['annotationData' => $this->workspaceData($arguments)])
            ->registerActions([
                Action::make('closeCanvas')->cancelParentActions($this->getName())->action(function (): void {
                    // Native partial reconciliation must still remove the closed action.
                    if (class_exists(PartialsComponentHook::class)) {
                        $this->skipHostRender();
                    }
                }),
                Action::make('saveImageAnnotations')->action(fn (array $arguments): array => $this->save($sourceArguments, $arguments)),
                ...($this->replacePdfUsing === null ? [] : [Action::make('replaceEditedPdf')
                    ->action(fn (array $arguments): array => $this->replacePdf($sourceArguments, $arguments))]),
            ]);
    }

    /** @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function workspaceData(array $arguments): array
    {
        $data = ['error' => self::text('unavailable')];
        try {
            $source = $this->resolveSource($arguments);
            if ($source !== null) {
                $profile = $this->resolveProfile($arguments, $source);
                $layer = app(ImageAnnotationStore::class)->read($source->target, $source->layer, $this->annotationConnection);
                $data = [
                    'name' => $source->name, 'url' => $source->url, 'mediaType' => $source->mediaType,
                    'sdkStyleBaseUrl' => CanvasAssets::baseUrl(),
                    ...($source->mediaType === 'pdf' ? ['pdfOptions' => ['maxPages' => $profile->maxPages]] : []), ...$layer, 'profile' => get_object_vars($profile),
                    'pdfEditorMaxBytes' => $source->mediaType === 'pdf' && $this->replacePdfUsing !== null && ! $profile->readOnly
                        && ($this->preservePdfAnnotations || ! app(ImageAnnotationStore::class)->hasAnnotations($source->target, $this->annotationConnection)) ? $this->pdfEditorMaxBytes : null,
                    'preservePdfAnnotations' => $this->preservePdfAnnotations,
                    'ticket' => Crypt::encryptString(json_encode([
                        'scope' => $this->scope($source), 'expires' => now()->addHours(2)->timestamp,
                    ], JSON_THROW_ON_ERROR)),
                ];
            }
        } catch (QueryException) {
            $data = ['error' => self::text('storage')];
        } catch (Throwable) {
            // Source callbacks and signed URLs are private and should not be rendered as error messages.
        }

        return $data;
    }

    /** @param array<string, mixed> $arguments */
    private function resolveSource(array $arguments): ?ImageAnnotationSource
    {
        if ($this->annotationSource === null || $this->isDisabled() || ! $this->isAuthorized()) {
            return null;
        }

        $source = $this->evaluate($this->annotationSource, ['arguments' => $arguments]);

        return $source instanceof ImageAnnotationSource ? $source : null;
    }

    /** @param array<string, mixed> $arguments */
    private function resolveProfile(array $arguments, ?ImageAnnotationSource $source = null): ImageAnnotationProfile
    {
        $profile = $this->evaluate($this->annotationProfile, ['arguments' => $arguments]);

        $profile = $profile instanceof ImageAnnotationProfile ? $profile : new ImageAnnotationProfile(maxPages: $source?->mediaType === 'pdf' ? 2000 : 1);
        if ($source?->mediaType !== 'pdf' && in_array('text-highlight', $profile->tools, true)) {
            $profile = new ImageAnnotationProfile(...[...get_object_vars($profile), 'tools' => array_values(array_diff($profile->tools, ['text-highlight']))]);
        }

        return $profile;
    }

    private function scope(ImageAnnotationSource $source): string
    {
        $wire = $this->getLivewire();
        if (! $wire instanceof Component) {
            throw new MediaFailure('annotation_unavailable', 'Annotations require a Livewire owner.');
        }

        return hash('sha256', serialize([$source->target->key, $source->layer, $wire->getId(),
            request()->session()->getId(), $this->getName(), $this->annotationConnection]));
    }

    /** @param array<string, mixed> $claim */
    private function matchesSource(?ImageAnnotationSource $source, array $claim): bool
    {
        return $source !== null && is_string($claim['scope'] ?? null) && is_int($claim['expires'] ?? null)
            && $claim['expires'] > now()->timestamp && hash_equals($this->scope($source), $claim['scope']);
    }

    private function skipHostRender(): void
    {
        $wire = $this->getLivewire();
        if ($wire instanceof Component) {
            $wire->skipRender();
            if (class_exists(PartialsComponentHook::class)) {
                app(PartialsComponentHook::class)->skipPartialRender($wire);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $sourceArguments
     * @param  array<string, mixed>  $request
     * @return array{saved?: bool, error?: string}
     */
    private function replacePdf(array $sourceArguments, array $request): array
    {
        $this->skipHostRender();
        $replace = $this->replacePdfUsing;
        if ($replace === null || ! is_string($ticket = $request['ticket'] ?? null) || strlen($ticket) > 2048
            || ! is_string($encoded = $request['pdf'] ?? null) || strlen($encoded) > 4 * (int) ceil($this->pdfEditorMaxBytes / 3)) {
            return ['error' => self::text('pdf_editor_save_failed')];
        }

        try {
            $source = $this->resolveSource($sourceArguments);
            $claim = json_decode(Crypt::decryptString($ticket), true, flags: JSON_THROW_ON_ERROR);
            if ($source === null || $source->mediaType !== 'pdf' || ! is_array($claim) || ! $this->matchesSource($source, $claim)) {
                return ['error' => self::text('stale')];
            }

            $bytes = base64_decode($encoded, strict: true);
            if ($bytes === false || strlen($bytes) > $this->pdfEditorMaxBytes || ! str_starts_with($bytes, '%PDF-')
                || ! str_ends_with(rtrim($bytes), '%%EOF') || (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) !== 'application/pdf') {
                return ['error' => self::text('pdf_editor_save_failed')];
            }

            return Cache::lock('fff:pdf-edit:'.$source->target->key, 60)->block(5, function () use ($sourceArguments, $claim, $replace, $bytes, $request): array {
                $current = $this->resolveSource($sourceArguments);
                if ($current === null || $current->mediaType !== 'pdf' || ! $this->matchesSource($current, $claim)
                    || $this->resolveProfile($sourceArguments, $current)->readOnly) {
                    return ['error' => self::text('stale')];
                }
                $store = app(ImageAnnotationStore::class);
                $nextRevision = hash('sha256', $bytes);
                $nextTarget = $current->target->withRevision($nextRevision);
                if ($this->preservePdfAnnotations) {
                    $profile = $this->resolveProfile($sourceArguments, $current);
                    $sourcePages = $request['sourcePages'] ?? null;
                    if (! is_int($sourcePages) || $nextTarget->key === $current->target->key) {
                        return ['error' => self::text('pdf_editor_save_failed')];
                    }
                    $destinations = PdfAnnotationPageMap::destinations($request['pages'] ?? null, $sourcePages, $profile->maxPages);
                    $store->stagePdfLayers($current->target, $nextTarget, $destinations, $sourcePages, $this->annotationConnection);
                } elseif ($store->hasAnnotations($current->target, $this->annotationConnection)) {
                    return ['error' => self::text('pdf_editor_annotations')];
                }

                return $this->evaluate($replace, [
                    'source' => $current, 'bytes' => $bytes, 'arguments' => $sourceArguments,
                    'nextRevision' => $nextRevision, 'nextTarget' => $nextTarget,
                ]) === true
                    ? ['saved' => true]
                    : ['error' => self::text('pdf_editor_save_failed')];
            });
        } catch (DecryptException) {
            return ['error' => self::text('stale')];
        } catch (Throwable) {
            return ['error' => self::text('pdf_editor_save_failed')];
        }
    }

    /** @param array<string, mixed> $sourceArguments
     * @param  array<string, mixed>  $request
     * @return array{revision?: int, error?: string, conflict?: bool}
     */
    private function save(array $sourceArguments, array $request): array
    {
        $this->skipHostRender();

        if (! is_string($ticket = $request['ticket'] ?? null) || strlen($ticket) > 2048
            || ! is_int($revision = $request['revision'] ?? null) || $revision < 0 || $revision >= 4294967295
            || ! is_string($operation = $request['operation'] ?? null) || ! preg_match('/^[a-zA-Z0-9-]{16,64}$/D', $operation)
            || ! is_array($shapes = $request['shapes'] ?? null)) {
            return ['error' => self::text('invalid')];
        }

        try {
            $source = $this->resolveSource($sourceArguments);
            $claim = json_decode(Crypt::decryptString($ticket), true, flags: JSON_THROW_ON_ERROR);
            if ($source === null || ! is_array($claim) || ! $this->matchesSource($source, $claim)) {
                return ['error' => self::text('stale'), 'conflict' => true];
            }
            $save = function () use ($sourceArguments, $claim, $revision, $operation, $shapes): int {
                $current = $this->resolveSource($sourceArguments);
                if ($current === null || ! $this->matchesSource($current, $claim)) {
                    throw new MediaFailure('annotation_revision_conflict', 'The document has changed.');
                }

                return app(ImageAnnotationStore::class)->save($current->target, $current->layer, $revision, $operation,
                    $shapes, $this->resolveProfile($sourceArguments, $current), $this->annotationConnection);
            };
            $next = $source->mediaType === 'pdf'
                ? Cache::lock('fff:pdf-edit:'.$source->target->key, 60)->block(5, $save)
                : app(ImageAnnotationStore::class)->save($source->target, $source->layer, $revision, $operation,
                    $shapes, $this->resolveProfile($sourceArguments, $source), $this->annotationConnection);

            return ['revision' => $next];
        } catch (MediaFailure $error) {
            return match ($error->reason) {
                'annotation_revision_conflict', 'annotation_operation_reused' => ['error' => self::text('conflict'), 'conflict' => true],
                'annotation_geometry_invalid', 'annotation_layer_limit' => ['error' => self::text('invalid')],
                default => ['error' => self::text('unavailable')],
            };
        } catch (DecryptException) {
            return ['error' => self::text('stale'), 'conflict' => true];
        } catch (Throwable) {
            return ['error' => self::text('save_failed')];
        }
    }

    private static function text(string $key): string
    {
        return Translations::get('filament-flex-fields::image-annotations.'.$key);
    }
}
