<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\Uploads;

use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaDescriptor;
use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaFailure;
use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaWrite;
use Bjanczak\FilamentFlexFields\Support\Media\MediaOs;
use Bjanczak\FilamentFlexFields\Support\Media\Sources\MediaSource;
use Bjanczak\FilamentFlexFields\Support\Media\Storage\MediaAddress;
use Closure;
use DateTimeImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/** Bounded offset transport. HTTP authentication and admission must resolve scope server-side. */
final class LocalResumableUploads
{
    public function __construct(
        private readonly UploadSessionRepository $sessions,
        private readonly MediaOs $media,
        private readonly LocalUploadOptions $options,
    ) {}

    public function create(UploadScope $scope, string $originalName, int $bytes): UploadSession
    {
        if ($bytes < 0 || $bytes > $this->options->maxBytes) {
            throw new MediaFailure('size_rejected', 'Upload exceeds its byte limit.');
        }
        MediaAddress::filename($originalName);
        $id = (string) Str::uuid();
        $session = new UploadSession($id, $scope->fingerprint(), 'local', $this->options->disk,
            $id.'.upload', $originalName, $bytes, 0, $bytes === 0 ? 'uploaded' : 'uploading',
            (new DateTimeImmutable)->modify('+'.$this->options->expiresAfterSeconds.' seconds'),
            metadata: ['local' => ['rootKey' => $this->options->rootKey()]]);
        $root = $this->options->root;
        if ((! is_dir($root) && ! @mkdir($root, 0700, true)) || is_link($root) || ! is_writable($root)) {
            throw new MediaFailure('upload_storage_unavailable', 'Private upload storage is unavailable.');
        }
        $path = $this->path($session);
        $file = @fopen($path, 'x+b');
        if (! is_resource($file)) {
            throw new MediaFailure('upload_storage_unavailable', 'Unable to create private upload.');
        }
        fclose($file);
        if (! chmod($path, 0600)) {
            @unlink($path);
            throw new MediaFailure('upload_storage_unavailable', 'Unable to secure private upload.');
        }
        try {
            $this->sessions->create($session);
        } catch (Throwable $error) {
            @unlink($path);
            throw $error;
        }

        return $session;
    }

    public function retrieveOwnedSession(UploadScope $scope, string $id): UploadSession
    {
        $session = $this->sessions->find($scope, $id);
        $this->path($session);

        return $session;
    }

    /** @param resource $input Borrowed input; never closed by the service. */
    public function append(UploadScope $scope, string $id, int $offset, mixed $input, int $length, ?UploadChecksum $checksum = null): UploadSession
    {
        $session = $this->retrieveOwnedSession($scope, $id);
        $this->writable($session);
        if (! is_resource($input) || $length < 1 || $length > $this->options->maxChunkBytes || $offset < 0
            || $offset !== $session->offset || $length > $session->bytes - $offset) {
            throw new MediaFailure($offset !== $session->offset ? 'upload_offset_conflict' : 'upload_chunk_rejected', 'Upload offset or chunk length is invalid.');
        }
        $chunk = tmpfile();
        if (! is_resource($chunk)) {
            throw new MediaFailure('upload_storage_unavailable', 'Unable to allocate upload chunk.');
        }
        try {
            $hash = hash_init($checksum !== null ? $checksum->algorithm : 'sha256');
            $copied = 0;
            while ($copied < $length) {
                $data = fread($input, max(1, min(65536, $length - $copied)));
                if ($data === false || $data === '') {
                    throw new MediaFailure('upload_chunk_incomplete', 'Upload chunk stopped before completion.');
                }
                $copied += strlen($data);
                if (fwrite($chunk, $data) !== strlen($data)) {
                    throw new MediaFailure('upload_storage_unavailable', 'Unable to buffer upload chunk.');
                }
                hash_update($hash, $data);
            }
            // A fixed length is authoritative; an overlong request cannot silently become the next chunk.
            if (fread($input, 1) !== '') {
                throw new MediaFailure('upload_chunk_rejected', 'Upload chunk exceeds its declared length.');
            }
            $digest = hash_final($hash, true);
            if ($checksum !== null && ! hash_equals($checksum->digest, $digest)) {
                throw new MediaFailure('upload_checksum_mismatch', 'Upload chunk checksum does not match.');
            }
            rewind($chunk);

            return $this->locked($session, function ($file) use ($scope, $id, $offset, $length, $chunk): UploadSession {
                $current = $this->retrieveOwnedSession($scope, $id);
                $this->writable($current);
                if ($current->offset !== $offset) {
                    throw new MediaFailure('upload_offset_conflict', 'Upload offset changed concurrently.');
                }
                $stat = fstat($file);
                if ($stat === false || $stat['size'] < $offset || ! ftruncate($file, $offset) || fseek($file, $offset) !== 0) {
                    throw new MediaFailure('upload_integrity_failed', 'Upload source does not match its committed offset.');
                }
                if (stream_copy_to_stream($chunk, $file, $length) !== $length || ! fflush($file)) {
                    ftruncate($file, $offset);
                    throw new MediaFailure('upload_storage_unavailable', 'Unable to persist upload chunk.');
                }
                if (function_exists('fsync') && ! fsync($file)) {
                    ftruncate($file, $offset);
                    throw new MediaFailure('upload_storage_unavailable', 'Unable to synchronize upload chunk.');
                }

                // A crash before this short SQL commit leaves a tail, truncated on the next append.
                return $this->sessions->mutate($scope, $id, function (UploadSession $next) use ($current, $offset, $length): UploadSession {
                    $this->writable($next);
                    if ($next->revision !== $current->revision || $next->offset !== $offset) {
                        throw new MediaFailure('upload_offset_conflict', 'Upload offset changed concurrently.');
                    }

                    return $next->evolve(['offset' => $offset + $length, 'status' => $offset + $length === $next->bytes ? 'uploaded' : 'uploading']);
                });
            });
        } finally {
            fclose($chunk);
        }
    }

    public function complete(UploadScope $scope, string $id, MediaWrite $intent): StagedUpload
    {
        $session = $this->retrieveOwnedSession($scope, $id);
        if ($session->status === 'staged') {
            $staged = $this->streamStaged($scope, $id);
            $intent->policy?->validate($staged->descriptor);

            return $staged;
        }
        // Processing belongs to the normal record-save pipeline, not temporary transfer finalization.
        if ($intent->processors !== []) {
            throw new InvalidArgumentException('Resumable finalization accepts inspection only; configure processors on record persistence.');
        }
        $token = bin2hex(random_bytes(16));
        $claimed = $this->locked($session, function ($file) use ($scope, $id, $token): UploadSession {
            return $this->sessions->mutate($scope, $id, function (UploadSession $current) use ($token): UploadSession {
                $this->unexpired($current);
                $operation = $current->metadata['verification'] ?? null;
                $stale = $current->status === 'verifying' && is_array($operation)
                    && is_int($operation['startedAt'] ?? null) && time() > $operation['startedAt'] + $this->options->verificationLeaseSeconds;
                if ($current->offset !== $current->bytes || (! in_array($current->status, ['uploaded', 'failed'], true) && ! $stale)) {
                    throw new MediaFailure('upload_session_conflict', 'Upload is incomplete or verification is still running.');
                }

                return $current->evolve(['status' => 'verifying', 'metadata' => [...$current->metadata,
                    'verification' => ['token' => $token, 'startedAt' => time()]]]);
            });
        });
        $prepared = null;
        try {
            $prepared = $this->media->inspect(MediaSource::path($this->path($claimed), $claimed->originalName), $intent);
            $descriptor = $prepared->file;
            if ($descriptor->bytes !== $claimed->bytes) {
                throw new MediaFailure('upload_integrity_failed', 'Upload size changed before verification.');
            }
            $this->sessions->mutate($scope, $id, function (UploadSession $current) use ($token, $descriptor): UploadSession {
                $this->assertVerification($current, $token);
                $this->unexpired($current);

                return $current->evolve(['status' => 'staged', 'metadata' => [...$current->metadata,
                    'descriptor' => ['bytes' => $descriptor->bytes, 'mimeType' => $descriptor->mimeType, 'sha256' => $descriptor->sha256,
                        'originalName' => $descriptor->originalName, 'width' => $descriptor->width, 'height' => $descriptor->height]]]);
            });
        } catch (Throwable $error) {
            try {
                $this->sessions->mutate($scope, $id, function (UploadSession $current) use ($token): UploadSession {
                    $this->assertVerification($current, $token);

                    return $current->evolve(['status' => 'failed']);
                });
            } catch (Throwable) {
                // Another operation has fenced this result; never overwrite its state.
            }
            throw $error;
        } finally {
            $prepared?->close();
        }

        return $this->streamStaged($scope, $id);
    }

    public function streamStaged(UploadScope $scope, string $id): StagedUpload
    {
        $session = $this->retrieveOwnedSession($scope, $id);
        $this->unexpired($session);
        $data = $session->metadata['descriptor'] ?? null;
        if ($session->status !== 'staged' || ! is_array($data) || ! is_int($data['bytes'] ?? null)
            || ! is_string($data['sha256'] ?? null) || ! preg_match('/^[a-f0-9]{64}$/D', $data['sha256'])
            || ! is_string($data['mimeType'] ?? null) || ! is_string($data['originalName'] ?? null)) {
            throw new MediaFailure('upload_session_conflict', 'Upload is not available for attachment.');
        }

        return new StagedUpload($id, new MediaDescriptor($data['bytes'], $data['mimeType'], $data['sha256'], $data['originalName'],
            is_int($data['width'] ?? null) ? $data['width'] : null, is_int($data['height'] ?? null) ? $data['height'] : null), $this->path($session));
    }

    public function abort(UploadScope $scope, string $id): UploadSession
    {
        $session = $this->retrieveOwnedSession($scope, $id);
        if (in_array($session->status, ['aborted', 'expired'], true)) {
            @unlink($this->path($session));

            return $session;
        }

        return $this->locked($session, function ($file) use ($scope, $id): UploadSession {
            $aborted = $this->sessions->mutate($scope, $id, static function (UploadSession $current): UploadSession {
                if (in_array($current->status, ['accepted', 'completed'], true)) {
                    throw new MediaFailure('upload_session_conflict', 'Accepted media cannot be aborted.');
                }

                return $current->evolve(['status' => $current->expiresAt->getTimestamp() <= time() ? 'expired' : 'aborted']);
            });
            if (! @unlink($this->path($aborted)) && file_exists($this->path($aborted))) {
                throw new MediaFailure('upload_cleanup_failed', 'Upload was aborted but private cleanup must be retried.');
            }

            return $aborted;
        });
    }

    private function unexpired(UploadSession $session): void
    {
        if ($session->expiresAt->getTimestamp() <= time()) {
            throw new MediaFailure('upload_session_expired', 'Upload session has expired.');
        }
    }

    private function writable(UploadSession $session): void
    {
        $this->unexpired($session);
        if ($session->status !== 'uploading') {
            throw new MediaFailure('upload_session_conflict', 'Upload session does not accept chunks.');
        }
    }

    private function assertVerification(UploadSession $session, string $token): void
    {
        $operation = $session->metadata['verification'] ?? null;
        if ($session->status !== 'verifying' || ! is_array($operation) || ($operation['token'] ?? null) !== $token) {
            throw new MediaFailure('upload_session_conflict', 'Upload verification was superseded.');
        }
    }

    private function path(UploadSession $session): string
    {
        if ($session->transport !== 'local' || $session->disk !== $this->options->disk || $session->path !== $session->id.'.upload'
            || ($session->metadata['local']['rootKey'] ?? null) !== $this->options->rootKey()) {
            throw new MediaFailure('upload_source_unavailable', 'Upload source does not belong to this transport.');
        }

        return rtrim($this->options->root, '/').'/'.$session->path;
    }

    /** @template T
     * @param  Closure(resource): T  $action
     * @return T
     */
    private function locked(UploadSession $session, Closure $action): mixed
    {
        $path = $this->path($session);
        if (is_link($path)) {
            throw new MediaFailure('upload_source_unavailable', 'Upload source is not a private regular file.');
        }
        $file = @fopen($path, 'r+b');
        if (! is_resource($file)) {
            throw new MediaFailure('upload_source_unavailable', 'Upload source is unavailable.');
        }
        try {
            if (! flock($file, LOCK_EX | LOCK_NB)) {
                throw new MediaFailure('upload_lock_unavailable', 'Upload is busy.');
            }

            return $action($file);
        } finally {
            flock($file, LOCK_UN);
            fclose($file);
        }
    }
}
