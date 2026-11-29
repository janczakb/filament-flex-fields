<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\Annotations;

use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaFailure;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use stdClass;

/** Storage for an already authorized image target and layer. */
final class ImageAnnotationStore
{
    private const LAYERS = 'flex_image_annotation_layers';

    private const OPERATIONS = 'flex_image_annotation_operations';

    public function __construct(private readonly ImageAnnotationGeometry $geometry) {}

    /** @return array{revision: int, shapes: list<array<string, mixed>>} */
    public function read(ImageAnnotationTarget $target, string $layer, ?string $connection = null): array
    {
        $row = $this->layer(DB::connection($connection), $target, $this->key($layer))->first(['revision', 'shapes']);
        if ($row === null) {
            return ['revision' => 0, 'shapes' => []];
        }

        return ['revision' => (int) $row->revision, 'shapes' => json_decode((string) $row->shapes, true, flags: JSON_THROW_ON_ERROR)];
    }

    public function hasAnnotations(ImageAnnotationTarget $target, ?string $connection = null): bool
    {
        return DB::connection($connection)->table(self::LAYERS)
            ->where('target_key', $target->key)->whereJsonLength('shapes', '>', 0)->exists();
    }

    /**
     * Stage the replacement's layers before exposing the new PDF version. The
     * source revision remains readable until the storage compare-and-replace.
     *
     * @param  array<int, list<array{int, int}>>  $destinations
     */
    public function stagePdfLayers(ImageAnnotationTarget $source, ImageAnnotationTarget $destination, array $destinations, int $sourcePages, ?string $connection = null): void
    {
        $database = DB::connection($connection);
        $database->transaction(function () use ($database, $source, $destination, $destinations, $sourcePages): void {
            foreach ($database->table(self::LAYERS)->where('target_key', $source->key)->lazyById(32) as $layer) {
                if (! $layer instanceof stdClass) {
                    throw $this->conflict();
                }
                $shapes = json_decode((string) $layer->shapes, true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($shapes)) {
                    throw $this->conflict();
                }
                $mapped = PdfAnnotationPageMap::remap($shapes, $destinations, $sourcePages);
                $existing = $this->layer($database, $destination, (string) $layer->layer_key)->first(['shapes']);
                if ($existing !== null) {
                    if (json_decode((string) $existing->shapes, true, flags: JSON_THROW_ON_ERROR) != $mapped) {
                        throw $this->conflict();
                    }

                    continue;
                }
                if ($mapped !== []) {
                    $database->table(self::LAYERS)->insert([
                        'target_key' => $destination->key, 'layer_key' => $layer->layer_key,
                        'revision' => 1, 'shapes' => json_encode($mapped, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    ]);
                }
            }
        });
    }

    /** @param array<mixed> $shapes */
    public function save(ImageAnnotationTarget $target, string $layer, int $expectedRevision, string $operation, array $shapes,
        ImageAnnotationProfile $profile, ?string $connection = null): int
    {
        if ($profile->readOnly) {
            throw new MediaFailure('annotation_read_only', 'This annotation layer is read-only.');
        }
        if ($expectedRevision < 0 || $expectedRevision >= 4294967295) {
            throw new InvalidArgumentException('The expected annotation revision is out of range.');
        }

        $layerKey = $this->key($layer);
        $operationKey = $this->key($operation);
        $payload = $this->geometry->encode($shapes, $profile);
        $fingerprint = hash('sha256', $expectedRevision.':'.$payload);
        $database = DB::connection($connection);

        return $database->transaction(function () use ($database, $target, $layerKey, $operationKey, $expectedRevision, $fingerprint, $payload): int {
            if ($expectedRevision === 0) {
                $database->table(self::LAYERS)->insertOrIgnore([
                    'target_key' => $target->key, 'layer_key' => $layerKey, 'revision' => 0, 'shapes' => '[]',
                ]);
            }
            $layer = $this->layer($database, $target, $layerKey)->lockForUpdate()->first(['id', 'revision']);
            if ($layer === null) {
                throw $this->conflict();
            }
            $operation = $database->table(self::OPERATIONS)->where('layer_id', $layer->id)
                ->where('operation_key', $operationKey)->first(['payload_hash', 'revision']);
            if ($operation !== null) {
                if (! hash_equals((string) $operation->payload_hash, $fingerprint)) {
                    throw new MediaFailure('annotation_operation_reused', 'The operation was already used for different changes.');
                }

                return (int) $operation->revision;
            }
            if ((int) $layer->revision !== $expectedRevision) {
                throw $this->conflict();
            }

            $revision = $expectedRevision + 1;
            $changed = $database->table(self::LAYERS)->where('id', $layer->id)->where('revision', $expectedRevision)
                ->update(['revision' => $revision, 'shapes' => $payload]);
            if ($changed !== 1) {
                throw $this->conflict();
            }
            $database->table(self::OPERATIONS)->insert([
                'layer_id' => $layer->id, 'operation_key' => $operationKey, 'payload_hash' => $fingerprint, 'revision' => $revision,
            ]);

            return $revision;
        }, attempts: 3);
    }

    private function layer(Connection $database, ImageAnnotationTarget $target, string $layerKey): Builder
    {
        return $database->table(self::LAYERS)->where('target_key', $target->key)->where('layer_key', $layerKey);
    }

    private function key(string $value): string
    {
        if ($value === '' || strlen($value) > 128) {
            throw new InvalidArgumentException('Use a non-empty annotation identifier of at most 128 bytes.');
        }

        return hash('sha256', $value);
    }

    private function conflict(): MediaFailure
    {
        return new MediaFailure('annotation_revision_conflict', 'The annotation layer has changed. Reload it before saving.');
    }
}
