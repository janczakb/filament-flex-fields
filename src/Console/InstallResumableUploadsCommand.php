<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Console;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'fff:uploads:install')]
final class InstallResumableUploadsCommand extends Command
{
    protected $signature = 'fff:uploads:install';

    protected $description = 'Publish the optional resumable upload session migration without running it';

    public function handle(Filesystem $files): int
    {
        $directory = database_path('migrations');
        $files->ensureDirectoryExists($directory);
        if ($files->glob($directory.'/*_create_flex_upload_sessions.php') !== []) {
            $this->components->info('The optional upload migration is already published. No files were changed.');

            return self::SUCCESS;
        }
        $source = dirname(__DIR__, 2).'/database/optional-migrations/uploads/create_flex_upload_sessions.php.stub';
        $target = $directory.'/'.date('Y_m_d_His').'_create_flex_upload_sessions.php';
        $contents = $files->get($source);
        $handle = @fopen($target, 'xb');
        if (! is_resource($handle)) {
            $this->components->error('Unable to publish the optional upload migration.');

            return self::FAILURE;
        }
        try {
            if (fwrite($handle, $contents) !== strlen($contents)) {
                fclose($handle);
                $handle = null;
                $files->delete($target);
                $this->components->error('Unable to publish the optional upload migration.');

                return self::FAILURE;
            }
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }
        $this->components->info('Optional upload migration published. Review it, then run your application migrations explicitly.');

        return self::SUCCESS;
    }
}
