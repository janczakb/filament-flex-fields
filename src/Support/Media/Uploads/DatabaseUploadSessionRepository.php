<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\Uploads;

use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaFailure;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;

final class DatabaseUploadSessionRepository implements UploadSessionRepository
{
    public function __construct(private readonly ConnectionInterface $connection, private readonly string $prefix = 'fff_')
    {
        UploadSessionSchema::validatePrefix($prefix);
    }

    public function create(UploadSession $session): void
    {
        $this->sessions()->insert([...$this->values($session), 'created_at' => Date::now(), 'updated_at' => Date::now()]);
    }

    public function find(UploadScope $scope, string $id): UploadSession
    {
        $row = $this->owned($scope, $id)->first();
        if ($row === null) {
            throw new MediaFailure('upload_session_not_found', 'Upload session is unavailable.');
        }

        return $this->decode($row);
    }

    public function mutate(UploadScope $scope, string $id, Closure $change): UploadSession
    {
        return $this->connection->transaction(function () use ($scope, $id, $change): UploadSession {
            $row = $this->owned($scope, $id)->lockForUpdate()->first();
            if ($row === null) {
                throw new MediaFailure('upload_session_not_found', 'Upload session is unavailable.');
            }
            $current = $this->decode($row);
            $next = $change($current);
            if ($next->id !== $current->id || $next->scopeKey !== $current->scopeKey || $next->transport !== $current->transport
                || $next->disk !== $current->disk || $next->path !== $current->path || $next->bytes !== $current->bytes
                || $next->originalName !== $current->originalName || $next->revision !== $current->revision
                || ($current->transport === 'local' && ($next->metadata['local']['rootKey'] ?? null) !== ($current->metadata['local']['rootKey'] ?? null))) {
                throw new InvalidArgumentException('Session mutation cannot replace its identity or revision.');
            }
            $next = $next->revised($current->revision + 1);
            $updated = $this->owned($scope, $id)->where('revision', $current->revision)->update([
                ...$this->values($next), 'updated_at' => Date::now(),
            ]);
            if ($updated !== 1) {
                throw new MediaFailure('upload_session_conflict', 'Upload session changed concurrently.');
            }

            return $next;
        });
    }

    public function putPart(UploadScope $scope, string $id, UploadPart $part): void
    {
        $this->mutate($scope, $id, function (UploadSession $session) use ($part): UploadSession {
            if (! in_array($session->status, ['uploading', 'completing'], true)) {
                throw new MediaFailure('upload_session_conflict', 'Upload parts cannot change in this state.');
            }
            $query = $this->connection->table($this->prefix.'upload_parts')->where('session_id', $session->id)->where('part_number', $part->number);
            $existing = $query->first();
            if ($existing !== null) {
                if ((int) $existing->bytes !== $part->bytes || $existing->etag !== $part->etag || $existing->checksum !== $part->checksum) {
                    throw new MediaFailure('upload_part_conflict', 'Upload part already has different authoritative data.');
                }
            } else {
                $query->insert($this->partValues($session->id, $part));
            }

            return $session;
        });
    }

    public function parts(UploadScope $scope, string $id): array
    {
        $this->find($scope, $id);
        $rows = $this->connection->table($this->prefix.'upload_parts')->where('session_id', $id)->orderBy('part_number')->limit(10001)->get();
        if ($rows->count() > 10000) {
            throw new MediaFailure('upload_parts_invalid', 'Upload parts exceed their budget.');
        }

        return array_values($rows->map(static fn (\stdClass $row): UploadPart => new UploadPart((int) $row->part_number, (int) $row->bytes, (string) $row->etag, $row->checksum === null ? null : (string) $row->checksum))->all());
    }

    public function replaceParts(UploadScope $scope, string $id, array $parts, int $expectedRevision): UploadSession
    {
        if (count($parts) > 10000) {
            throw new InvalidArgumentException('Upload parts exceed their budget.');
        }
        $numbers = [];
        foreach ($parts as $part) {
            if (! $part instanceof UploadPart || isset($numbers[$part->number])) {
                throw new InvalidArgumentException('Upload parts must have distinct typed numbers.');
            }
            $numbers[$part->number] = true;
        }

        return $this->mutate($scope, $id, function (UploadSession $session) use ($parts, $expectedRevision): UploadSession {
            if ($session->revision !== $expectedRevision || $session->status !== 'completing') {
                throw new MediaFailure('upload_session_conflict', 'Upload completion changed concurrently.');
            }
            $this->connection->table($this->prefix.'upload_parts')->where('session_id', $session->id)->delete();
            foreach (array_chunk($parts, 100) as $chunk) {
                $this->connection->table($this->prefix.'upload_parts')->insert(array_map(fn (UploadPart $part): array => $this->partValues($session->id, $part), $chunk));
            }

            return $session;
        });
    }

    public function bindTemporary(UploadScope $scope, string $id, string $filename, string $fileKey): UploadSession
    {
        if ($filename === '' || strlen($filename) > 1024 || str_contains($filename, '/') || str_contains($filename, '\\') || preg_match('/[\x00-\x1f\x7f]/', $filename)
            || ! preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/D', $fileKey)) {
            throw new InvalidArgumentException('Invalid temporary attachment binding.');
        }

        return $this->mutate($scope, $id, static function (UploadSession $session) use ($filename, $fileKey): UploadSession {
            if ($session->status !== 'staged' || $session->expiresAt->getTimestamp() <= time()) {
                throw new MediaFailure('upload_session_conflict', 'Only staged uploads can be attached to a form.');
            }
            if (isset($session->metadata['temporary'])) {
                return $session;
            }

            return $session->evolve(['metadata' => [...$session->metadata, 'temporary' => ['filename' => $filename, 'fileKey' => $fileKey]]]);
        });
    }

    private function sessions(): Builder
    {
        return $this->connection->table($this->prefix.'upload_sessions');
    }

    private function owned(UploadScope $scope, string $id): Builder
    {
        return $this->sessions()->where('id', $id)->where('scope_key', $scope->fingerprint());
    }

    private function decode(\stdClass $row): UploadSession
    {
        return new UploadSession((string) $row->id, (string) $row->scope_key, (string) $row->transport, (string) $row->disk,
            (string) $row->path, (string) $row->original_name, (int) $row->bytes, (int) $row->offset, (string) $row->status,
            new DateTimeImmutable((string) $row->expires_at, new DateTimeZone('UTC')), (int) $row->revision,
            json_decode((string) $row->metadata, true, flags: JSON_THROW_ON_ERROR),
            $row->receipt === null ? null : json_decode((string) $row->receipt, true, flags: JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private function values(UploadSession $session): array
    {
        return ['id' => $session->id, 'scope_key' => $session->scopeKey, 'transport' => $session->transport, 'disk' => $session->disk,
            'path' => $session->path, 'original_name' => $session->originalName, 'bytes' => $session->bytes, 'offset' => $session->offset,
            'status' => $session->status, 'expires_at' => $session->expiresAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'), 'revision' => $session->revision,
            'source_root_key' => $session->transport === 'local' && is_array($session->metadata['local'] ?? null) && is_string($session->metadata['local']['rootKey'] ?? null)
                ? $session->metadata['local']['rootKey'] : null,
            'metadata' => json_encode($session->metadata, JSON_THROW_ON_ERROR), 'receipt' => $session->receipt === null ? null : json_encode($session->receipt, JSON_THROW_ON_ERROR)];
    }

    /** @return array<string, int|string|null> */
    private function partValues(string $id, UploadPart $part): array
    {
        return ['session_id' => $id, 'part_number' => $part->number, 'bytes' => $part->bytes, 'etag' => $part->etag, 'checksum' => $part->checksum];
    }
}
