<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\Uploads;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use InvalidArgumentException;

/** Explicit installer only; never register this schema as an automatic package migration. */
final class UploadSessionSchema
{
    public static function validatePrefix(string $prefix): void
    {
        if (! preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $prefix)) {
            throw new InvalidArgumentException('Invalid upload table prefix.');
        }
    }

    public static function create(Builder $schema, string $prefix = 'fff_'): void
    {
        self::validatePrefix($prefix);
        $schema->create($prefix.'upload_sessions', function (Blueprint $table) use ($prefix): void {
            $table->uuid('id')->primary();
            $table->char('scope_key', 64);
            $table->string('transport', 64);
            $table->string('disk', 128);
            $table->text('path');
            $table->text('original_name');
            $table->unsignedBigInteger('bytes');
            $table->unsignedBigInteger('offset')->default(0);
            $table->string('status', 24);
            $table->unsignedBigInteger('revision')->default(0);
            $table->text('metadata');
            $table->text('receipt')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->char('source_root_key', 64)->nullable();
            $table->timestamp('source_deleted_at')->nullable();
            $table->timestamp('cleanup_attempted_at')->nullable();
            $table->unsignedBigInteger('cleanup_attempts')->default(0);
            $table->index(['transport', 'disk', 'source_root_key', 'source_deleted_at', 'cleanup_attempts', 'cleanup_attempted_at', 'expires_at'], $prefix.'upload_local_retention');
            $table->index(['scope_key', 'status', 'expires_at'], $prefix.'upload_scope_status_expiry');
            $table->index(['status', 'expires_at'], $prefix.'upload_status_expiry');
        });
        $schema->create($prefix.'upload_parts', function (Blueprint $table) use ($prefix): void {
            $table->uuid('session_id');
            $table->unsignedInteger('part_number');
            $table->unsignedBigInteger('bytes');
            $table->string('etag', 1024);
            $table->string('checksum', 512)->nullable();
            $table->primary(['session_id', 'part_number'], $prefix.'upload_parts_primary');
        });
    }
}
