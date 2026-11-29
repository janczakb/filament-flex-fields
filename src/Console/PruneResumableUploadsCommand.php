<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Console;

use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaFailure;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\Retention\LocalUploadRetention;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'fff:uploads:prune')]
final class PruneResumableUploadsCommand extends Command
{
    protected $signature = 'fff:uploads:prune {--limit=100 : Maximum expired local sessions to inspect, from 1 to 1000} {--json : Print redacted structured results}';

    protected $description = 'Explicitly prune expired private LOCAL resumable sources; never permanent media or S3';

    public function handle(LocalUploadRetention $retention): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 1 || $limit > 1000) {
            $this->components->error('Use a limit between 1 and 1000.');

            return self::INVALID;
        }
        try {
            $report = $retention->run($limit);
        } catch (MediaFailure $failure) {
            $this->components->error($failure->reason === 'upload_retention_disabled'
                ? 'Optional local upload retention is disabled.' : 'Private upload retention storage is unavailable.');

            return self::FAILURE;
        }
        if ($this->option('json')) {
            $this->line(json_encode($report->toArray(), JSON_THROW_ON_ERROR));
        } else {
            $this->line("Scanned: {$report->scanned}; expired: {$report->expired}; deleted: {$report->deleted}; missing: {$report->missing}; retry: {$report->retry}; conflicts: {$report->conflicts}; invalid: {$report->invalid}.");
        }

        return $report->retry === 0 && $report->invalid === 0 ? self::SUCCESS : self::FAILURE;
    }
}
