<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\FileUpload\Media\Processing;

use Filament\Forms\Components\BaseFileUpload;
use Filament\Schemas\Contracts\HasSchemas;
use InvalidArgumentException;
use JsonException;
use Throwable;

/** Batches transport only: every field still resolves and authorizes its own files. */
final class ProcessingStatusBatch
{
    public const MAX_KEYS = 100;

    public const MAX_FILES_PER_FIELD = 1000;

    public const MAX_RESPONSE_BYTES = 1048576;

    /**
     * @param  array<array-key, mixed>  $componentKeys
     * @return array<string, array{files: array<array-key, mixed>|null, error: string|null}>
     */
    public function read(HasSchemas $livewire, array $componentKeys): array
    {
        if (count($componentKeys) > self::MAX_KEYS) {
            throw new InvalidArgumentException('Media processing status request exceeds its limits.');
        }

        /** @var list<string> $keys */
        $keys = [];
        foreach ($componentKeys as $key) {
            if (! is_string($key) || $key === '' || strlen($key) > 2048 || preg_match('/[\x00-\x1f\x7f]/', $key)) {
                throw new InvalidArgumentException('Media processing status request is invalid.');
            }

            if (! in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        }

        $result = [];
        // Reserve room for every key and generic error even when large file maps exhaust the budget.
        $remainingBytes = self::MAX_RESPONSE_BYTES;
        foreach ($keys as $key) {
            $remainingBytes -= strlen(json_encode($key, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)) + 96;
        }

        foreach ($keys as $key) {
            $result[$key] = ['files' => null, 'error' => 'unavailable'];
            try {
                $field = $livewire->getSchemaComponent($key, withHidden: false);
                if (! $field instanceof BaseFileUpload || ! method_exists($field, 'getMediaProcessingFiles')) {
                    continue;
                }

                $files = $field->getMediaProcessingFiles();
                if (! is_array($files)) {
                    continue;
                }

                if (count($files) > self::MAX_FILES_PER_FIELD) {
                    $result[$key]['error'] = 'status_budget_exceeded';

                    continue;
                }

                try {
                    $bytes = strlen(json_encode($files, JSON_THROW_ON_ERROR));
                } catch (JsonException) {
                    continue;
                }

                if ($bytes > $remainingBytes) {
                    $result[$key]['error'] = 'status_budget_exceeded';

                    continue;
                }

                $remainingBytes -= $bytes;
                $result[$key] = ['files' => $files, 'error' => null];
            } catch (Throwable) {
                // Hidden/missing fields and failed authorization have the same public response.
            }
        }

        return $result;
    }
}
