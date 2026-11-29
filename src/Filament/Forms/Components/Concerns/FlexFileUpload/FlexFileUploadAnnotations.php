<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Filament\Forms\Components\Concerns\FlexFileUpload;

use Bjanczak\FilamentFlexFields\Filament\Actions\ImageAnnotationsAction;
use Bjanczak\FilamentFlexFields\Support\Media\Annotations\ImageAnnotationSource;
use Bjanczak\FilamentFlexFields\Support\Media\Annotations\ImageAnnotationTarget;
use Closure;
use Filament\Facades\Filament;
use Filament\Forms\Components\BaseFileUpload;

/** @mixin BaseFileUpload */
trait FlexFileUploadAnnotations
{
    private ?Closure $imageAnnotationTarget = null;

    private ?Closure $configureImageAnnotations = null;

    /** Return the authorized target and current version for the selected file. */
    public function imageAnnotations(Closure $targetUsing, ?Closure $configure = null): static
    {
        if ($this->imageAnnotationTarget === null) {
            $this->registerActions([fn (): ImageAnnotationsAction => $this->makeImageAnnotationsAction()]);
        }

        $this->imageAnnotationTarget = $targetUsing;
        $this->configureImageAnnotations = $configure;

        return $this;
    }

    public function hasImageAnnotations(): bool
    {
        return $this->imageAnnotationTarget !== null && ! $this->isDisabled();
    }

    private function makeImageAnnotationsAction(): ImageAnnotationsAction
    {
        $action = ImageAnnotationsAction::make();
        $this->evaluate($this->configureImageAnnotations, ['action' => $action]);

        return $action->visible(fn (): bool => $this->hasImageAnnotations())
            ->sourceUsing(function (array $arguments): ?ImageAnnotationSource {
                $key = $arguments['fileKey'] ?? null;
                $actor = Filament::getCurrentPanel() === null ? auth()->guard()->id() : Filament::auth()->id();

                if (! $this->hasImageAnnotations() || $actor === null || ! is_string($key) || strlen($key) > 128) {
                    return null;
                }

                $file = ($this->getRawState() ?? [])[$key] ?? null;
                if ($file === null) {
                    return null;
                }
                $target = $this->evaluate($this->imageAnnotationTarget, ['fileKey' => $key, 'file' => $file]);
                if (! $target instanceof ImageAnnotationTarget) {
                    return null;
                }
                $source = $this->resolveFileViewerItem($key, original: true, includePdf: true);

                return $source === null ? null : new ImageAnnotationSource($target, $source['name'], $source['url'], 'user:'.$actor,
                    $source['type'] === 'application/pdf' ? 'pdf' : 'image');
            });
    }
}
