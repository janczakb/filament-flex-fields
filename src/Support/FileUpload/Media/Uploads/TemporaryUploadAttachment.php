<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\FileUpload\Media\Uploads;

use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaFailure;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\LocalResumableUploads;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\UploadScope;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\UploadSessionRepository;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/** Bridges a verified server-owned session into existing form persistence, without a browser re-upload. */
final class TemporaryUploadAttachment
{
    public function __construct(private readonly UploadSessionRepository $sessions, private readonly LocalResumableUploads $uploads) {}

    /** The caller must resolve scope and authorize the current field again before calling.
     * No permanent media is created and no record is accepted here.
     *
     * @return array{fileKey: string, file: TemporaryUploadedFile}
     */
    public function stage(UploadScope $scope, string $id): array
    {
        $staged = $this->uploads->streamStaged($scope, $id);
        $extension = strtolower(pathinfo($staged->descriptor->originalName, PATHINFO_EXTENSION));
        $extension = preg_match('/^[a-z0-9]{1,16}$/D', $extension) ? $extension : 'bin';
        $session = $this->sessions->bindTemporary($scope, $id, 'fff-'.Str::uuid().'.'.$extension, (string) Str::uuid());
        $binding = $session->metadata['temporary'] ?? null;
        if (! is_array($binding) || ! is_string($binding['filename'] ?? null) || ! is_string($binding['fileKey'] ?? null)) {
            throw new MediaFailure('upload_attachment_invalid', 'Temporary upload binding is unavailable.');
        }
        $filename = $binding['filename'];
        $path = FileUploadConfiguration::path($filename);
        $disk = FileUploadConfiguration::storage();
        $descriptor = $staged->descriptor;
        $matches = static function (string $candidate) use ($disk, $descriptor): bool {
            if (! $disk->exists($candidate) || $disk->size($candidate) !== $descriptor->bytes) {
                return false;
            }
            $input = $disk->readStream($candidate);
            if (! is_resource($input)) {
                return false;
            }
            try {
                $hash = hash_init('sha256');

                return hash_update_stream($hash, $input) === $descriptor->bytes && hash_equals($descriptor->sha256, hash_final($hash));
            } finally {
                fclose($input);
            }
        };
        if (! $matches($path)) {
            // A partial/crashed attempt never becomes the published temporary file.
            // Each attempt owns its scratch key; concurrent retries publish identical verified bytes.
            $scratch = $path.'.part-'.Str::uuid();
            $input = $staged->open();
            try {
                if (! $disk->put($scratch, $input, ['visibility' => 'private']) || ! $matches($scratch) || ! $disk->move($scratch, $path)) {
                    throw new MediaFailure('upload_attachment_failed', 'Could not attach the staged upload.');
                }
            } finally {
                fclose($input);
                $disk->delete($scratch);
            }
        }
        // Cancellation/expiry during the copy cannot turn into a new form attachment.
        $this->uploads->streamStaged($scope, $id);
        if (! $disk->put($path.'.json', json_encode([
            'name' => $descriptor->originalName, 'type' => $descriptor->mimeType, 'size' => $descriptor->bytes,
        ], JSON_THROW_ON_ERROR), ['visibility' => 'private'])) {
            throw new MediaFailure('upload_attachment_failed', 'Could not attach upload metadata.');
        }

        return ['fileKey' => $binding['fileKey'], 'file' => TemporaryUploadedFile::createFromLivewire($filename)];
    }
}
