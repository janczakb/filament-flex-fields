<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\Uploads\Retention;

use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaFailure;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\LocalUploadOptions;
use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use Throwable;

/** Explicit, bounded LOCAL-source cleanup. No permanent media, Livewire tmp or S3 access. */
final readonly class LocalUploadRetention
{
    /** @var Closure(string):bool */
    private Closure $unlink;

    /** @var Closure():DateTimeImmutable */
    private Closure $clock;

    /** @param null|Closure(string):bool $unlink
     * @param  null|Closure():DateTimeImmutable  $clock
     */
    public function __construct(
        private SqlLocalUploadRetentionRepository $repository,
        private LocalUploadOptions $options,
        private bool $enabled = false,
        ?Closure $unlink = null,
        ?Closure $clock = null,
    ) {
        $this->unlink = $unlink ?? static fn (string $path): bool => @unlink($path);
        $this->clock = $clock ?? static fn (): DateTimeImmutable => new DateTimeImmutable;
    }

    public function run(int $limit = 100): LocalUploadRetentionReport
    {
        if (! $this->enabled) {
            throw new MediaFailure('upload_retention_disabled', 'Optional local upload retention is disabled.');
        }
        if ($limit < 1 || $limit > 1000) {
            throw new InvalidArgumentException('Upload retention limit must be between 1 and 1000.');
        }
        $root = realpath($this->options->root);
        if ($root === false || is_link($this->options->root) || ! is_dir($root)
            || ! is_readable($root) || ! is_writable($root) || ! is_executable($root)) {
            throw new MediaFailure('upload_retention_root', 'Private upload retention storage is unavailable.');
        }
        $cutoff = ($this->clock)();
        $candidates = $this->repository->candidates($this->options, $cutoff, $limit);
        $expired = $deleted = $missing = $retry = $conflicts = $invalid = 0;
        $issues = [];
        foreach ($candidates as $candidate) {
            $claimed = $this->repository->claim($candidate, $cutoff);
            if ($claimed === null) {
                $conflicts++;

                continue;
            }
            $expired += $candidate->status === 'expired' ? 0 : 1;
            $safeId = preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/D', $claimed->id) === 1;
            if (! $safeId || ! preg_match('/^[a-f0-9]{64}$/D', $claimed->scopeKey)
                || $claimed->path !== $claimed->id.'.upload' || $claimed->disk !== $this->options->disk
                || $claimed->rootKey !== $this->options->rootKey() || $claimed->revision < 0) {
                $invalid++;
                $retry++;
                $issues[] = ['id' => $safeId ? $claimed->id : 'invalid-session', 'reason' => 'invalid_identity'];

                continue;
            }
            try {
                $outcome = $this->remove($root.'/'.$claimed->id.'.upload');
            } catch (Throwable) {
                $outcome = 'retry';
            }
            if ($outcome === 'invalid' || $outcome === 'retry') {
                $invalid += $outcome === 'invalid' ? 1 : 0;
                $retry++;
                $issues[] = ['id' => $claimed->id, 'reason' => $outcome === 'invalid' ? 'invalid_source' : 'cleanup_retry'];

                continue;
            }
            if (! $this->repository->deleted($claimed, ($this->clock)())) {
                $conflicts++;
                $retry++;
                $issues[] = ['id' => $claimed->id, 'reason' => 'cleanup_acknowledgement_conflict'];

                continue;
            }
            $deleted += $outcome === 'deleted' ? 1 : 0;
            $missing += $outcome === 'missing' ? 1 : 0;
        }

        return new LocalUploadRetentionReport(count($candidates), $expired, $deleted, $missing, $retry, $conflicts, $invalid, $issues);
    }

    /** No database transaction is held while inspecting, locking or deleting files. */
    private function remove(string $path): string
    {
        clearstatcache(true, $path);
        $before = @lstat($path);
        if ($before === false) {
            return file_exists($path) || is_link($path) ? 'retry' : 'missing';
        }
        // Only regular files; never follow a symlink, directory, socket or named pipe.
        if (($before['mode'] & 0170000) !== 0100000) {
            return 'invalid';
        }
        $file = @fopen($path, 'rb');
        if (! is_resource($file)) {
            return 'retry';
        }
        try {
            if (! flock($file, LOCK_EX | LOCK_NB)) {
                return 'retry';
            }
            $opened = fstat($file);
            clearstatcache(true, $path);
            $current = @lstat($path);
            if ($opened === false || $current === false || ($current['mode'] & 0170000) !== 0100000
                || $current['ino'] !== $opened['ino'] || $current['dev'] !== $opened['dev']
                || $current['ino'] !== $before['ino'] || $current['dev'] !== $before['dev']) {
                return 'retry';
            }
            if (! ($this->unlink)($path)) {
                return 'retry';
            }
            clearstatcache(true, $path);

            return ! file_exists($path) && ! is_link($path) ? 'deleted' : 'retry';
        } finally {
            flock($file, LOCK_UN);
            fclose($file);
        }
    }
}
