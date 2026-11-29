<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Playground;

use Bjanczak\FilamentFlexFields\Filament\Actions\ImageAnnotationsAction;
use Bjanczak\FilamentFlexFields\Support\Media\Annotations\CanvasAssets;
use Bjanczak\FilamentFlexFields\Support\Media\Annotations\ImageAnnotationSource;
use Bjanczak\FilamentFlexFields\Support\Media\Annotations\ImageAnnotationTarget;
use Bjanczak\FilamentFlexFields\Support\Translations;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

final class ImageAnnotationsPlayground
{
    public static function action(): ImageAnnotationsAction
    {
        return ImageAnnotationsAction::make()
            ->label(fn (): string => Translations::get('filament-flex-fields::image-annotations.demo_button'))
            ->sourceUsing(function (): ImageAnnotationSource {
                return new ImageAnnotationSource(
                    new ImageAnnotationTarget(self::scope(), 'sample-photo', CanvasAssets::SAMPLE_REVISION),
                    'Harbor review',
                    CanvasAssets::sampleUrl('sample.jpg'),
                    'review',
                );
            });
    }

    public static function pdfAction(): ImageAnnotationsAction
    {
        return ImageAnnotationsAction::make('annotatePdf')
            ->label(fn (): string => Translations::get('filament-flex-fields::image-annotations.demo_pdf'))
            ->sourceUsing(function (): ImageAnnotationSource {
                $disk = Storage::disk('local');
                $path = self::pdfPath();
                $edited = $disk instanceof FilesystemAdapter && $disk->exists($path);

                return new ImageAnnotationSource(
                    new ImageAnnotationTarget(self::scope(), 'sample-pdf', $edited ? hash_file('sha256', $disk->path($path)) ?: CanvasAssets::SAMPLE_REVISION : CanvasAssets::SAMPLE_REVISION),
                    'Project review.pdf',
                    $edited ? $disk->temporaryUrl($path, now()->addHours(2)) : CanvasAssets::sampleUrl('sample.pdf'),
                    'review',
                    'pdf',
                );
            })
            ->pdfDocumentEditor(function (string $bytes): bool {
                $path = Storage::disk('local')->path(self::pdfPath());
                File::ensureDirectoryExists(dirname($path));
                File::replace($path, $bytes, 0600);

                return hash_file('sha256', $path) === hash('sha256', $bytes);
            }, preserveAnnotations: true);
    }

    public static function uploadTarget(mixed $file): ?ImageAnnotationTarget
    {
        return $file instanceof TemporaryUploadedFile
            ? new ImageAnnotationTarget(self::scope(), 'upload', $file->getFilename())
            : null;
    }

    private static function pdfPath(): string
    {
        return 'livewire-tmp/fff-document-'.hash('sha256', self::scope()).'.pdf';
    }

    private static function scope(): string
    {
        return 'playground:'.hash('sha256', request()->session()->getId());
    }
}
