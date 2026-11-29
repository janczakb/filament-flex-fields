<?php

declare(strict_types=1);

use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaFailure;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\DatabaseUploadSessionRepository;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\Http\UploadHttpRoutes;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\LocalResumableUploads;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\LocalUploadOptions;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\UploadSessionRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

it('keeps resumable services disabled and optional tables absent by default', function (): void {
    expect(config('filament-flex-fields.file_upload.resumable.enabled'))->toBeFalse()
        ->and(DB::connection()->getSchemaBuilder()->hasTable('fff_upload_sessions'))->toBeFalse();
    expect(fn () => app(UploadSessionRepository::class))->toThrow(MediaFailure::class, 'not been enabled');
    expect(fn () => app(LocalResumableUploads::class))->toThrow(MediaFailure::class, 'not been enabled');
});

it('resolves configured sessions lazily without creating their tables', function (): void {
    config()->set('filament-flex-fields.file_upload.resumable.enabled', true);
    config()->set('filament-flex-fields.file_upload.resumable.table_prefix', 'custom_');
    config()->set('filament-flex-fields.file_upload.resumable.local.chunk_bytes', 1048576);
    expect(app(UploadSessionRepository::class))->toBeInstanceOf(DatabaseUploadSessionRepository::class)
        ->and(app(LocalUploadOptions::class)->maxChunkBytes)->toBe(1048576)
        ->and(app(LocalUploadOptions::class)->root)->toBe(storage_path('app/private/flex-upload-sessions'))
        ->and(DB::connection()->getSchemaBuilder()->hasTable('custom_upload_sessions'))->toBeFalse();
});

it('rejects malformed opt-in limits instead of silently coercing them', function (): void {
    config()->set('filament-flex-fields.file_upload.resumable.enabled', true);
    config()->set('filament-flex-fields.file_upload.resumable.local.chunk_bytes', 'unbounded');
    expect(fn () => app(LocalUploadOptions::class))->toThrow(InvalidArgumentException::class, 'integers');
});

it('does not expose an upload endpoint until both opt-in switches are enabled', function (): void {
    $name = 'filament-flex-fields.uploads.tus';
    expect(Route::has($name))->toBeFalse();
    config()->set('filament-flex-fields.file_upload.resumable.enabled', true);
    UploadHttpRoutes::register();
    expect(Route::has($name))->toBeFalse();
    config()->set('filament-flex-fields.file_upload.resumable.http.enabled', true);
    UploadHttpRoutes::register();
    Route::getRoutes()->refreshNameLookups();
    $route = Route::getRoutes()->getByName($name);
    expect($route)->not->toBeNull()
        ->and($route->gatherMiddleware())->toBe(['web', 'auth', 'throttle:120,1'])
        ->and($route->methods())->toContain('HEAD', 'PATCH', 'DELETE', 'OPTIONS', 'POST');
});
