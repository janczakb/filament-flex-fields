<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Console;

use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\ImageEditSessionStore;
use Illuminate\Console\Command;

final class PruneImageEditsCommand extends Command
{
    protected $signature = 'fff:images:prune-edits {--limit=100 : Maximum expired editing workspaces to remove}';

    protected $description = 'Remove expired private AI edit candidates, preserving accepted form drafts and permanent media';

    public function handle(ImageEditSessionStore $store): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 1 || $limit > 1000) {
            $this->components->error('Use a limit between 1 and 1000.');

            return self::INVALID;
        }
        $this->components->info('Expired editing workspaces removed: '.$store->prune($limit));

        return self::SUCCESS;
    }
}
