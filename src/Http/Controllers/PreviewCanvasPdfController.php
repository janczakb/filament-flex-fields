<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Http\Controllers;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class PreviewCanvasPdfController
{
    public const ROUTE = 'filament-flex-fields.media.canvas.temporary-pdf';

    public const MAX_BYTES = 104857600;

    /** Call only after the field has authorized its temporary PDF. */
    public static function signedUrl(TemporaryUploadedFile $file): string
    {
        return URL::temporarySignedRoute(self::ROUTE, now()->addMinutes(15), [
            'filename' => $file->getFilename(),
            'owner' => self::owner(request()),
        ], absolute: false);
    }

    public function __invoke(Request $request, string $filename): StreamedResponse
    {
        $owner = $request->query('owner');
        abort_unless(is_string($owner) && hash_equals(self::owner($request), $owner), 403);
        abort_unless((bool) preg_match('/\A[a-zA-Z0-9_+=-][a-zA-Z0-9_+.=-]{0,254}\z/', $filename), 404);

        $disk = FileUploadConfiguration::storage();
        abort_unless($disk instanceof FilesystemAdapter && $disk->getAdapter() instanceof LocalFilesystemAdapter, 404);
        $path = FileUploadConfiguration::path($filename, false);
        abort_unless($disk->exists($path) && $disk->size($path) <= self::MAX_BYTES, 404);
        $stream = $disk->readStream($path);
        abort_unless(is_resource($stream), 404);

        return response()->streamDownload(static function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 'document.pdf', [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private static function owner(Request $request): string
    {
        return hash('sha256', serialize([$request->session()->getId(), FileUploadConfiguration::disk()]));
    }
}
