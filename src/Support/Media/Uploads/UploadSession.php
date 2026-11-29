<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\Uploads;

use DateTimeImmutable;
use InvalidArgumentException;

final readonly class UploadSession
{
    /** @param array<string, mixed> $metadata
     * @param  array<string, mixed>|null  $receipt
     */
    public function __construct(
        public string $id,
        public string $scopeKey,
        public string $transport,
        public string $disk,
        public string $path,
        public string $originalName,
        public int $bytes,
        public int $offset,
        public string $status,
        public DateTimeImmutable $expiresAt,
        public int $revision = 0,
        public array $metadata = [],
        public ?array $receipt = null,
    ) {
        if (! preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/D', $id)
            || ! preg_match('/^[a-f0-9]{64}$/D', $scopeKey) || ! preg_match('/^[a-z][a-z0-9_-]{0,63}$/D', $transport)
            || $disk === '' || strlen($disk) > 128 || $path === '' || strlen($path) > 1024
            || preg_match('//u', $originalName) !== 1 || $originalName === '' || strlen($originalName) > 1024 || preg_match('/[\x00-\x1f\x7f]/', $originalName)
            || $bytes < 0 || $offset < 0 || $offset > $bytes || $revision < 0
            || ! in_array($status, ['created', 'uploading', 'uploaded', 'verifying', 'staged', 'accepted', 'aborting', 'aborted', 'expired', 'completing', 'completed', 'failed'], true)) {
            throw new InvalidArgumentException('Invalid upload session.');
        }
        if (strlen(json_encode($metadata, JSON_THROW_ON_ERROR)) > 32768 || strlen(json_encode($receipt, JSON_THROW_ON_ERROR)) > 32768) {
            throw new InvalidArgumentException('Upload session metadata exceeds its budget.');
        }
    }

    /** @param array<string, mixed> $changes */
    public function evolve(array $changes): self
    {
        if (array_diff(array_keys($changes), ['offset', 'status', 'expiresAt', 'metadata', 'receipt']) !== []) {
            throw new InvalidArgumentException('Upload session identities are immutable.');
        }

        return new self(...array_replace(get_object_vars($this), $changes));
    }

    public function revised(int $revision): self
    {
        return new self(...array_replace(get_object_vars($this), ['revision' => $revision]));
    }

    /** Safe presentation; private paths, provider IDs and scope values never leave the server.
     * @return array{id: string, transport: string, bytes: int, offset: int, status: string, expiresAt: string, revision: int}
     */
    public function snapshot(): array
    {
        return ['id' => $this->id, 'transport' => $this->transport, 'bytes' => $this->bytes, 'offset' => $this->offset,
            'status' => $this->status, 'expiresAt' => $this->expiresAt->format(DATE_ATOM), 'revision' => $this->revision];
    }
}
