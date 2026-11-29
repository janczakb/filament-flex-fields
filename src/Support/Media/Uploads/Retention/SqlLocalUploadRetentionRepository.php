<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\Uploads\Retention;

use Bjanczak\FilamentFlexFields\Support\Media\Uploads\LocalUploadOptions;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\UploadSessionSchema;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;
use stdClass;

/** Console-only maintenance access. It cannot be used to resolve browser session ownership. */
final readonly class SqlLocalUploadRetentionRepository
{
    public function __construct(private ConnectionInterface $connection, private string $prefix = 'fff_')
    {
        UploadSessionSchema::validatePrefix($prefix);
    }

    /** @return list<LocalRetentionCandidate> */
    public function candidates(LocalUploadOptions $options, DateTimeImmutable $cutoff, int $limit): array
    {
        if ($limit < 1 || $limit > 1000) {
            throw new InvalidArgumentException('Upload retention limit must be between 1 and 1000.');
        }

        return array_values($this->eligible($options->disk, $options->rootKey(), $cutoff)
            ->orderBy('cleanup_attempts')
            ->orderBy('cleanup_attempted_at')->orderBy('expires_at')->orderBy('id')->limit($limit)->get()
            ->map(static fn (stdClass $row): LocalRetentionCandidate => new LocalRetentionCandidate(
                (string) $row->id, (string) $row->scope_key, (string) $row->disk, (string) $row->path,
                (string) $row->source_root_key, (string) $row->status, (int) $row->revision,
            ))->all());
    }

    public function claim(LocalRetentionCandidate $candidate, DateTimeImmutable $cutoff): ?LocalRetentionCandidate
    {
        $changed = $this->eligible($candidate->disk, $candidate->rootKey, $cutoff)
            ->where('id', $candidate->id)->where('scope_key', $candidate->scopeKey)
            ->where('path', $candidate->path)->where('revision', $candidate->revision)->update([
                'status' => 'expired', 'revision' => $candidate->revision + 1,
                'cleanup_attempted_at' => $this->utc($cutoff), 'cleanup_attempts' => $this->connection->raw('cleanup_attempts + 1'), 'updated_at' => $this->utc($cutoff),
            ]);

        return $changed === 1 ? $candidate->claimed() : null;
    }

    public function deleted(LocalRetentionCandidate $candidate, DateTimeImmutable $at): bool
    {
        return $this->connection->table($this->prefix.'upload_sessions')
            ->where('id', $candidate->id)->where('scope_key', $candidate->scopeKey)->where('transport', 'local')
            ->where('disk', $candidate->disk)->where('source_root_key', $candidate->rootKey)
            ->where('path', $candidate->path)->where('status', 'expired')->where('revision', $candidate->revision)
            ->whereNull('source_deleted_at')->update([
                'source_deleted_at' => $this->utc($at), 'updated_at' => $this->utc($at), 'revision' => $candidate->revision + 1,
            ]) === 1;
    }

    private function eligible(string $disk, string $rootKey, DateTimeImmutable $cutoff): Builder
    {
        return $this->connection->table($this->prefix.'upload_sessions')
            ->where('transport', 'local')->where('disk', $disk)->where('source_root_key', $rootKey)
            ->whereNull('source_deleted_at')->where('expires_at', '<=', $this->utc($cutoff))
            ->whereNotIn('status', ['accepted', 'completed']);
    }

    private function utc(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
