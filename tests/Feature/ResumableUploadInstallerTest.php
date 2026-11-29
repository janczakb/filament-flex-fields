<?php

declare(strict_types=1);

use Bjanczak\FilamentFlexFields\Console\InstallResumableUploadsCommand;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

it('does not create optional upload tables on package boot and publishes the migration only on explicit request', function (): void {
    expect(Schema::hasTable('fff_upload_sessions'))->toBeFalse()->and(Schema::hasTable('fff_upload_parts'))->toBeFalse();
    app(Kernel::class)->registerCommand(app(InstallResumableUploadsCommand::class));
    $previous = app()->databasePath();
    $directory = sys_get_temp_dir().'/fff-upload-install-'.Str::uuid();
    app()->useDatabasePath($directory);
    try {
        $this->artisan(InstallResumableUploadsCommand::class)->assertSuccessful();
        $files = glob($directory.'/migrations/*_create_flex_upload_sessions.php');
        expect($files)->toHaveCount(1)->and(file_get_contents($files[0]))->toContain('UploadSessionSchema::create');
        $this->artisan(InstallResumableUploadsCommand::class)->assertSuccessful();
        expect(glob($directory.'/migrations/*_create_flex_upload_sessions.php'))->toHaveCount(1)
            ->and(Schema::hasTable('fff_upload_sessions'))->toBeFalse();
    } finally {
        app()->useDatabasePath($previous);
        foreach (glob($directory.'/migrations/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($directory.'/migrations')) {
            rmdir($directory.'/migrations');
        }
        if (is_dir($directory)) {
            rmdir($directory);
        }
    }
});
