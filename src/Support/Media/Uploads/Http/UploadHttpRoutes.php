<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\Uploads\Http;

use Illuminate\Support\Facades\Route;
use InvalidArgumentException;

/** The endpoint is optional and deny-by-default without an application authorizer. */
final class UploadHttpRoutes
{
    public static function register(): void
    {
        if (config('filament-flex-fields.file_upload.resumable.enabled', false) !== true
            || config('filament-flex-fields.file_upload.resumable.http.enabled', false) !== true) {
            return;
        }
        $prefix = config('filament-flex-fields.file_upload.resumable.http.prefix', 'flex-fields/uploads');
        $middleware = config('filament-flex-fields.file_upload.resumable.http.middleware', ['web', 'auth', 'throttle:120,1']);
        if (! is_string($prefix) || ! preg_match('~^[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*$~D', $prefix)
            || ! is_array($middleware) || $middleware === []) {
            throw new InvalidArgumentException('Invalid optional upload HTTP configuration.');
        }
        foreach ($middleware as $name) {
            if (! is_string($name) || $name === '' || strlen($name) > 255) {
                throw new InvalidArgumentException('Invalid optional upload middleware.');
            }
        }
        Route::match(['HEAD', 'PATCH', 'DELETE', 'OPTIONS', 'POST'], $prefix.'/{id}', TusUploadController::class)
            ->middleware($middleware)
            ->where('id', '[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}')
            ->name('filament-flex-fields.uploads.tus');
    }
}
