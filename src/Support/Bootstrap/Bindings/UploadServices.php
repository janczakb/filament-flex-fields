<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Bootstrap\Bindings;

use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaFailure;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\DatabaseUploadSessionRepository;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\LocalResumableUploads;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\LocalUploadOptions;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\Retention\LocalUploadRetention;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\Retention\SqlLocalUploadRetentionRepository;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\UploadSessionRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/** Optional services stay inert until explicitly selected; registering them never queries a table. */
final class UploadServices
{
    public static function register(Application $app): void
    {
        if (! $app->bound(UploadSessionRepository::class)) {
            $app->scoped(UploadSessionRepository::class, static function (Application $app): UploadSessionRepository {
                self::assertEnabled();
                $connection = config('filament-flex-fields.file_upload.resumable.connection');
                $prefix = config('filament-flex-fields.file_upload.resumable.table_prefix', 'fff_');
                if (($connection !== null && ! is_string($connection)) || ! is_string($prefix)) {
                    throw new InvalidArgumentException('Invalid resumable upload database configuration.');
                }

                return new DatabaseUploadSessionRepository($app->make(DatabaseManager::class)->connection($connection), $prefix);
            });
        }
        if (! $app->bound(LocalUploadOptions::class)) {
            $app->scoped(LocalUploadOptions::class, static function (): LocalUploadOptions {
                self::assertEnabled();
                $root = config('filament-flex-fields.file_upload.resumable.local.root') ?? storage_path('app/private/flex-upload-sessions');
                $disk = config('filament-flex-fields.file_upload.resumable.local.disk', 'local');
                if (! is_string($root) || ! is_string($disk)) {
                    throw new InvalidArgumentException('Invalid resumable upload staging configuration.');
                }

                return new LocalUploadOptions(
                    root: $root, disk: $disk,
                    maxBytes: self::integer('max_bytes', 268435456),
                    maxChunkBytes: self::integer('chunk_bytes', 8388608),
                    expiresAfterSeconds: self::integer('expires_after_seconds', 86400),
                    verificationLeaseSeconds: self::integer('verification_lease_seconds', 300),
                );
            });
        }
        if (! $app->bound(LocalResumableUploads::class)) {
            $app->scoped(LocalResumableUploads::class);
        }
        if (! $app->bound(LocalUploadRetention::class)) {
            $app->scoped(LocalUploadRetention::class, static function (Application $app): LocalUploadRetention {
                self::assertEnabled();

                return new LocalUploadRetention(
                    new SqlLocalUploadRetentionRepository(
                        $app->make(DatabaseManager::class)->connection(config('filament-flex-fields.file_upload.resumable.connection')),
                        config('filament-flex-fields.file_upload.resumable.table_prefix', 'fff_'),
                    ),
                    $app->make(LocalUploadOptions::class),
                    enabled: config('filament-flex-fields.file_upload.resumable.retention.enabled', false) === true,
                );
            });
        }
    }

    private static function assertEnabled(): void
    {
        if (config('filament-flex-fields.file_upload.resumable.enabled', false) !== true) {
            throw new MediaFailure('upload_transport_disabled', 'Resumable uploads have not been enabled.');
        }
    }

    private static function integer(string $key, int $fallback): int
    {
        $value = config('filament-flex-fields.file_upload.resumable.local.'.$key, $fallback);
        if (! is_int($value)) {
            throw new InvalidArgumentException('Resumable upload limits must be integers.');
        }

        return $value;
    }
}
