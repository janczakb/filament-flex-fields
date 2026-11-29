<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\Uploads\S3;

use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaFailure;
use Bjanczak\FilamentFlexFields\Support\Media\Storage\MediaAddress;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\UploadPart;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\UploadScope;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\UploadSession;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\UploadSessionRepository;
use Closure;
use DateTimeImmutable;
use Illuminate\Support\Str;
use Throwable;

/** Direct-to-storage transport only. A completed object still requires Media OS inspection and acceptance. */
final class MultipartService
{
    /** @var Closure():DateTimeImmutable */
    private readonly Closure $clock;

    /** @param null|Closure():DateTimeImmutable $clock */
    public function __construct(
        private readonly UploadSessionRepository $sessions,
        private readonly MultipartClient $client,
        private readonly MultipartPolicy $policy,
        ?Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): DateTimeImmutable => new DateTimeImmutable;
    }

    public function start(UploadScope $scope, string $originalName, int $bytes): UploadSession
    {
        MediaAddress::filename($originalName);
        $size = $this->policy->partSize($bytes);
        $id = (string) Str::uuid();
        $session = new UploadSession(
            id: $id, scopeKey: $scope->fingerprint(), transport: 's3-multipart',
            disk: $this->policy->disk, path: $this->policy->prefix.'/'.$id.'/source',
            originalName: $originalName, bytes: $bytes, offset: 0, status: 'created',
            expiresAt: ($this->clock)()->modify('+'.$this->policy->sessionSeconds.' seconds'),
            metadata: ['multipart' => ['policy' => $this->policy->fingerprint(), 'partBytes' => $size]],
        );
        $this->sessions->create($session);
        $uploadId = null;
        try {
            $uploadId = $this->client->create($this->policy->bucket, $session->path, $this->provenance($session), $this->policy->sha256Parts);

            return $this->sessions->mutate($scope, $id, function (UploadSession $current) use ($uploadId): UploadSession {
                if ($current->status !== 'created') {
                    throw new MediaFailure('upload_conflict', 'The upload has changed.');
                }
                $metadata = $current->metadata;
                $metadata['multipart']['uploadId'] = $uploadId;

                return $current->evolve(['status' => 'uploading', 'metadata' => $metadata]);
            });
        } catch (Throwable $error) {
            if ($uploadId !== null) {
                try {
                    $this->client->abort($this->policy->bucket, $session->path, $uploadId);
                } catch (Throwable) {
                    // Provider lifecycle expiration is required as a last line of orphan cleanup.
                }
            }
            throw $error;
        }
    }

    /**
     * Reissue expired signatures for missing parts without restarting the upload.
     *
     * @param  list<int>  $numbers
     * @param  array<int,string>  $checksums  SHA256 base64, only when enabled by the server policy.
     * @return list<array{number:int,bytes:int,method:string,url:string,headers:array<string,string>,expiresAt:string}>
     */
    public function signParts(UploadScope $scope, string $id, array $numbers, array $checksums = []): array
    {
        $session = $this->session($scope, $id);
        $this->unexpired($session);
        if ($session->status !== 'uploading' || count($numbers) < 1 || count($numbers) > $this->policy->batchSize || count(array_unique($numbers, SORT_REGULAR)) !== count($numbers)) {
            throw new MediaFailure('upload_conflict', 'Invalid multipart signing request.');
        }
        $state = $this->state($session);
        $count = (int) ceil($session->bytes / $state['partBytes']);
        $expiresAt = min(($this->clock)()->modify('+'.$this->policy->signatureSeconds.' seconds'), $session->expiresAt);
        $requests = [];
        foreach ($numbers as $number) {
            $number = $this->partNumber($number, $count);
            $checksum = $checksums[$number] ?? null;
            if (($this->policy->sha256Parts && ! $this->validChecksum($checksum)) || (! $this->policy->sha256Parts && $checksum !== null)) {
                throw new MediaFailure('upload_checksum', 'Invalid multipart checksum.');
            }
            $bytes = min($state['partBytes'], $session->bytes - (($number - 1) * $state['partBytes']));
            $signed = $this->client->signPart($this->policy->bucket, $session->path, $state['uploadId'], $number, $bytes, $expiresAt, $checksum);
            $requests[] = ['number' => $number, 'bytes' => $bytes, 'method' => 'PUT', 'url' => $signed['url'], 'headers' => $signed['headers'], 'expiresAt' => $expiresAt->format(DATE_ATOM)];
        }

        return $requests;
    }

    /** @return list<UploadPart> Authoritative storage state; client acknowledgements are never accepted. */
    public function reconcile(UploadScope $scope, string $id): array
    {
        $session = $this->session($scope, $id);
        $this->unexpired($session);
        if (! in_array($session->status, ['uploading', 'completing'], true)) {
            throw new MediaFailure('upload_conflict', 'The upload is no longer receiving parts.');
        }

        return $this->listedParts($session) ?? [];
    }

    public function complete(UploadScope $scope, string $id): UploadSession
    {
        $session = $this->session($scope, $id);
        if (in_array($session->status, ['completed', 'staged', 'accepted'], true) && $session->receipt !== null) {
            return $session;
        }
        if ($session->status === 'completing') {
            $object = $this->client->head($this->policy->bucket, $session->path);
            if ($object !== null) {
                return $this->commit($scope, $session, $object);
            }
        }
        if ($session->status !== 'completing') {
            $this->unexpired($session);
        }
        $session = $this->claim($scope, $id, 'completing');
        $parts = $this->listedParts($session);
        if ($parts === null) {
            $object = $this->client->head($this->policy->bucket, $session->path);
            if ($object !== null) {
                return $this->commit($scope, $session, $object);
            }
            throw new MediaFailure('upload_uncertain', 'The multipart upload could not be reconciled.');
        }
        $state = $this->state($session);
        $expected = (int) ceil($session->bytes / $state['partBytes']);
        if (count($parts) !== $expected) {
            $this->releaseIncomplete($scope, $session);
            throw new MediaFailure('upload_incomplete', 'Not all upload parts have reached storage.');
        }
        foreach ($parts as $index => $part) {
            $length = min($state['partBytes'], $session->bytes - ($index * $state['partBytes']));
            if ($part->number !== $index + 1 || $part->bytes !== $length || ($this->policy->sha256Parts && ! $this->validChecksum($part->checksum))) {
                $this->releaseIncomplete($scope, $session);
                throw new MediaFailure('upload_part', 'Storage parts do not match the declared upload.');
            }
        }
        $session = $this->sessions->replaceParts($scope, $id, $parts, $session->revision);
        try {
            $this->client->complete($this->policy->bucket, $session->path, $state['uploadId'], $parts);
        } catch (Throwable $error) {
            // A timeout does not mean CompleteMultipartUpload failed. Preserve the completion intent.
            $object = $this->client->head($this->policy->bucket, $session->path);
            if ($object !== null) {
                return $this->commit($scope, $session, $object);
            }
            throw new MediaFailure('upload_uncertain', 'Storage completion is pending reconciliation. Retry status before starting another upload.', $error);
        }
        $object = $this->client->head($this->policy->bucket, $session->path);
        if ($object === null) {
            throw new MediaFailure('upload_uncertain', 'Storage completion has not been confirmed.');
        }

        return $this->commit($scope, $session, $object);
    }

    /** Bounded cleanup. If storage remains ambiguous, keep aborting and retry in a later cleanup batch. */
    public function abort(UploadScope $scope, string $id): UploadSession
    {
        $session = $this->session($scope, $id);
        if ($session->status === 'aborted') {
            return $session;
        }
        if ($session->status === 'created') {
            // A concurrent Create response is fenced by this state and compensates its own upload ID.
            return $this->sessions->mutate($scope, $id, static function (UploadSession $current): UploadSession {
                if ($current->status !== 'created') {
                    throw new MediaFailure('upload_conflict', 'The upload changed during cancellation.');
                }

                return $current->evolve(['status' => 'aborted']);
            });
        }
        $session = $this->claim($scope, $id, 'aborting');
        $state = $this->state($session);
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->client->abort($this->policy->bucket, $session->path, $state['uploadId']);
            if ($this->client->listParts($this->policy->bucket, $session->path, $state['uploadId'], 0) === null) {
                return $this->sessions->mutate($scope, $id, function (UploadSession $current) use ($session): UploadSession {
                    $this->fence($current, $session);

                    return $current->evolve(['status' => 'aborted']);
                });
            }
        }
        throw new MediaFailure('upload_uncertain', 'Storage has not confirmed the multipart abort.');
    }

    private function session(UploadScope $scope, string $id): UploadSession
    {
        $session = $this->sessions->find($scope, $id);
        $state = $session->metadata['multipart'] ?? null;
        if ($session->transport !== 's3-multipart' || $session->disk !== $this->policy->disk || ! is_array($state) || ($state['policy'] ?? null) !== $this->policy->fingerprint()) {
            throw new MediaFailure('upload_policy', 'The upload does not belong to this transport configuration.');
        }

        return $session;
    }

    /** @return array{uploadId:string,partBytes:int,operation?:array{token:string,kind:string,expires:int}} */
    private function state(UploadSession $session): array
    {
        $state = $session->metadata['multipart'] ?? null;
        if (! is_array($state) || ! is_string($state['uploadId'] ?? null) || ! is_int($state['partBytes'] ?? null) || $state['partBytes'] < 5242880) {
            throw new MediaFailure('upload_policy', 'The multipart session is not initialized.');
        }

        return $state;
    }

    private function claim(UploadScope $scope, string $id, string $kind): UploadSession
    {
        return $this->sessions->mutate($scope, $id, function (UploadSession $current) use ($kind): UploadSession {
            $state = $this->state($current);
            if ($kind === 'completing' && $current->status === 'uploading') {
                $this->unexpired($current);
            }
            $operation = $state['operation'] ?? null;
            if ($current->status !== 'uploading' && ($current->status !== $kind || ($operation['expires'] ?? PHP_INT_MAX) > ($this->clock)()->getTimestamp())) {
                throw new MediaFailure('upload_conflict', 'A different upload operation is already in progress.');
            }
            $metadata = $current->metadata;
            $metadata['multipart']['operation'] = ['token' => bin2hex(random_bytes(16)), 'kind' => $kind, 'expires' => ($this->clock)()->getTimestamp() + $this->policy->operationSeconds];

            return $current->evolve(['status' => $kind, 'metadata' => $metadata]);
        });
    }

    /** @return null|list<UploadPart> */
    private function listedParts(UploadSession $session): ?array
    {
        $state = $this->state($session);
        $limit = (int) ceil($session->bytes / $state['partBytes']);
        $parts = [];
        $marker = 0;
        do {
            $page = $this->client->listParts($this->policy->bucket, $session->path, $state['uploadId'], $marker);
            if ($page === null) {
                return null;
            }
            foreach ($page->parts as $part) {
                if ($part->number <= $marker || $part->number > $limit || isset($parts[$part->number]) || $part->bytes < 1 || $part->bytes > $state['partBytes'] || $part->etag === '' || strlen($part->etag) > 1024) {
                    throw new MediaFailure('upload_part', 'Storage returned invalid multipart progress.');
                }
                $parts[$part->number] = $part;
            }
            $next = $page->nextMarker;
            if ($next !== null && ($next <= $marker || $next > $limit || $page->parts === [] || $next !== max(array_keys($parts)))) {
                throw new MediaFailure('upload_part', 'Storage returned an invalid multipart cursor.');
            }
            $marker = $next ?? 0;
        } while ($next !== null);
        ksort($parts);

        return array_values($parts);
    }

    private function commit(UploadScope $scope, UploadSession $claimed, MultipartObject $object): UploadSession
    {
        if ($object->bytes !== $claimed->bytes || $object->etag === '' || array_diff_assoc($this->provenance($claimed), $object->metadata) !== []) {
            throw new MediaFailure('upload_integrity', 'The completed object does not match this upload session.');
        }

        return $this->sessions->mutate($scope, $claimed->id, function (UploadSession $current) use ($claimed, $object): UploadSession {
            if (in_array($current->status, ['completed', 'staged', 'accepted'], true) && $current->receipt !== null) {
                return $current;
            }
            $this->fence($current, $claimed);

            return $current->evolve(['status' => 'completed', 'offset' => $current->bytes, 'receipt' => [
                'transport' => 's3-multipart', 'disk' => $current->disk, 'path' => $current->path,
                'bytes' => $object->bytes, 'etag' => $object->etag, 'versionId' => $object->versionId,
                'requiresInspection' => true,
            ]]);
        });
    }

    private function releaseIncomplete(UploadScope $scope, UploadSession $session): void
    {
        $this->sessions->mutate($scope, $session->id, function (UploadSession $current) use ($session): UploadSession {
            $this->fence($current, $session);
            $metadata = $current->metadata;
            unset($metadata['multipart']['operation']);

            return $current->evolve(['status' => 'uploading', 'metadata' => $metadata]);
        });
    }

    private function fence(UploadSession $current, UploadSession $claimed): void
    {
        if ($current->status !== $claimed->status || ($this->state($current)['operation']['token'] ?? null) !== ($this->state($claimed)['operation']['token'] ?? null)) {
            throw new MediaFailure('upload_conflict', 'The upload operation has been superseded.');
        }
    }

    /** @return array<string,string> */
    private function provenance(UploadSession $session): array
    {
        return ['flex-upload-session' => $session->id, 'flex-upload-scope' => $session->scopeKey];
    }

    private function unexpired(UploadSession $session): void
    {
        if ($session->expiresAt <= ($this->clock)()) {
            throw new MediaFailure('upload_expired', 'The upload session has expired.');
        }
    }

    private function partNumber(mixed $number, int $count): int
    {
        if (! is_int($number) || $number < 1 || $number > $count) {
            throw new MediaFailure('upload_part', 'Invalid multipart part number.');
        }

        return $number;
    }

    private function validChecksum(?string $checksum): bool
    {
        return $checksum !== null && strlen($checksum) === 44 && strlen(base64_decode($checksum, true) ?: '') === 32;
    }
}
