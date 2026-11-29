<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\ImageEditing;

use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaFailure;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Throwable;

final class ImageEditCandidateStore
{
    public const FILENAME_PREFIX = 'fff-ai-';

    /** @param array<string, mixed> $scope */
    public function stage(ImageEditCandidate $candidate, array $scope): ImageEditPreview
    {
        $stem = pathinfo(str_replace('\\', '/', $candidate->name), PATHINFO_FILENAME);
        $stem = trim((string) preg_replace('/[^\pL\pN._ -]+/u', '-', $stem), '. -');
        $name = (mb_strcut($stem, 0, 90, 'UTF-8') ?: 'edited-image').'.'.$candidate->extension;
        // Livewire reads the embedded name on S3 and the sidecar on local disks.
        $filename = self::FILENAME_PREFIX.Str::random(30).'-meta'.str_replace('/', '_', base64_encode($name)).'-.'.$candidate->extension;
        $path = FileUploadConfiguration::path($filename, false);
        $disk = FileUploadConfiguration::storage();
        $metadata = json_encode(['name' => $name, 'type' => $candidate->mime, 'size' => strlen($candidate->bytes)], JSON_THROW_ON_ERROR);

        try {
            if (! $disk->put($path, $candidate->bytes, ['visibility' => 'private'])
                || (! FileUploadConfiguration::isUsingS3() && ! $disk->put($path.'.json', $metadata, ['visibility' => 'private']))) {
                throw new MediaFailure('image_edit_stage_failed', 'The edited image could not be staged.');
            }

            $file = TemporaryUploadedFile::createFromLivewire($filename);
            $token = Crypt::encryptString(json_encode([
                'scope' => $this->scopeHash($scope),
                'filename' => $filename,
                'disk' => FileUploadConfiguration::disk(),
                'digest' => hash('sha256', $candidate->bytes),
                'expires' => now()->addMinutes(30)->getTimestamp(),
            ], JSON_THROW_ON_ERROR));

            return new ImageEditPreview($name, $file->temporaryUrl(), $token);
        } catch (Throwable $error) {
            $disk->delete([$path, $path.'.json']);

            throw $error;
        }
    }

    /** @param array<string, mixed> $scope */
    public function resolve(string $token, array $scope): TemporaryUploadedFile
    {
        $claim = json_decode(Crypt::decryptString($token), true, 8, JSON_THROW_ON_ERROR);
        if (! is_array($claim) || ($claim['scope'] ?? null) !== $this->scopeHash($scope)
            || ($claim['disk'] ?? null) !== FileUploadConfiguration::disk()
            || ! is_int($claim['expires'] ?? null) || $claim['expires'] <= now()->getTimestamp()
            || ! is_string($claim['filename'] ?? null)
            || ! preg_match('~^fff-ai-[a-zA-Z0-9]{30}-meta[a-zA-Z0-9+_=]+-\.(jpg|png|webp)$~D', $claim['filename'])) {
            throw new MediaFailure('image_edit_candidate_invalid', 'The edited version is expired or does not belong to this image.');
        }

        $file = TemporaryUploadedFile::createFromLivewire($claim['filename']);
        $size = $file->exists() ? $file->getSize() : 0;
        if ($size < 1 || $size > ImageEditCandidate::MAX_BYTES) {
            throw new MediaFailure('image_edit_candidate_invalid', 'The edited version is unavailable.');
        }
        $stream = $file->readStream();
        if (! is_resource($stream)) {
            throw new MediaFailure('image_edit_candidate_invalid', 'The edited version is unavailable.');
        }
        try {
            $hash = hash_init('sha256');
            $bytes = hash_update_stream($hash, $stream, ImageEditCandidate::MAX_BYTES + 1);
            if ($bytes !== $size || hash_final($hash) !== ($claim['digest'] ?? null)) {
                throw new MediaFailure('image_edit_candidate_invalid', 'The edited version has changed.');
            }
        } finally {
            fclose($stream);
        }

        return $file;
    }

    /** @param array<string, mixed> $scope */
    private function scopeHash(array $scope): string
    {
        return hash('sha256', json_encode($scope, JSON_THROW_ON_ERROR));
    }
}
