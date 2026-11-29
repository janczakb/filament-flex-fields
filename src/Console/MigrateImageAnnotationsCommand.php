<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Console;

use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'fff:annotations:migrate')]
final class MigrateImageAnnotationsCommand extends Command
{
    protected $signature = 'fff:annotations:migrate {--database=} {--force} {--isolated}';

    protected $description = 'Run the optional image annotation migrations';

    public function handle(): int
    {
        $options = [
            '--path' => [dirname(__DIR__, 2).'/database/optional-migrations/annotations'],
            '--realpath' => true,
            '--force' => (bool) $this->option('force'),
        ];
        if (is_string($database = $this->option('database'))) {
            $options['--database'] = $database;
        }
        if ($this->option('isolated')) {
            $options['--isolated'] = true;
        }

        return $this->call('migrate', $options);
    }
}
