<?php

declare(strict_types=1);

use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaFailure;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\DatabaseUploadSessionRepository;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\S3\MultipartClient;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\S3\MultipartObject;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\S3\MultipartPage;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\S3\MultipartPolicy;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\S3\MultipartService;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\UploadPart;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\UploadScope;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\UploadSession;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\UploadSessionSchema;
use Illuminate\Support\Facades\DB;

final class S3MultipartFakeClient implements MultipartClient
{
    public array $uploads = [];

    public array $objects = [];

    public array $calls = [];

    public int $pageSize = 1;

    public bool $badCursor = false;

    public bool $loseCompleteResponse = false;

    public bool $completeWithoutObject = false;

    public int $abortRetains = 0;

    public ?Closure $duringCreate = null;

    public ?Closure $duringComplete = null;

    public ?Closure $duringList = null;

    public ?Closure $duringAbort = null;

    private function record(string $operation): void
    {
        expect(DB::connection()->transactionLevel())->toBe(0);
        $this->calls[] = $operation;
    }

    public function create(string $bucket, string $key, array $metadata, bool $sha256): string
    {
        $this->record('create');
        $id = 'upload-'.count($this->calls);
        $this->uploads[$id] = compact('bucket', 'key', 'metadata', 'sha256') + ['parts' => []];
        if ($this->duringCreate !== null) {
            ($this->duringCreate)($metadata['flex-upload-session']);
        }

        return $id;
    }

    public function signPart(string $bucket, string $key, string $uploadId, int $number, int $bytes, DateTimeImmutable $expiresAt, ?string $sha256): array
    {
        $this->record('sign');
        expect($this->uploads[$uploadId]['key'])->toBe($key)->and($this->uploads[$uploadId]['bucket'])->toBe($bucket);

        return ['url' => 'https://s3.example/'.$uploadId.'/'.$number.'?expires='.$expiresAt->getTimestamp(), 'headers' => $sha256 === null ? [] : ['x-amz-checksum-sha256' => $sha256]];
    }

    public function listParts(string $bucket, string $key, string $uploadId, int $marker): ?MultipartPage
    {
        $this->record('list:'.$marker);
        if ($this->duringList !== null) {
            ($this->duringList)();
        }
        if (! isset($this->uploads[$uploadId])) {
            return null;
        }
        $parts = array_values(array_filter($this->uploads[$uploadId]['parts'], fn (UploadPart $part): bool => $part->number > $marker));
        usort($parts, fn (UploadPart $a, UploadPart $b): int => $a->number <=> $b->number);
        $page = array_slice($parts, 0, $this->pageSize);
        $next = count($parts) > count($page) ? end($page)->number : null;

        return new MultipartPage($page, $this->badCursor ? $marker : $next);
    }

    public function complete(string $bucket, string $key, string $uploadId, array $parts): void
    {
        $this->record('complete');
        if ($this->duringComplete !== null) {
            ($this->duringComplete)();
        }
        if ($this->completeWithoutObject) {
            throw new RuntimeException('ambiguous network failure');
        }
        expect(array_map(fn (UploadPart $p): string => $p->etag, $parts))->toBe(array_map(fn (UploadPart $p): string => $p->etag, $this->uploads[$uploadId]['parts']));
        $this->objects[$key] = new MultipartObject(array_sum(array_map(fn (UploadPart $p): int => $p->bytes, $parts)), 'opaque-multipart-etag-2', $this->uploads[$uploadId]['metadata'], 'version-1');
        unset($this->uploads[$uploadId]);
        if ($this->loseCompleteResponse) {
            throw new RuntimeException('response lost after storage commit');
        }
    }

    public function abort(string $bucket, string $key, string $uploadId): void
    {
        $this->record('abort');
        if ($this->duringAbort !== null) {
            ($this->duringAbort)();
        }
        if ($this->abortRetains-- <= 0) {
            unset($this->uploads[$uploadId]);
        }
    }

    public function head(string $bucket, string $key): ?MultipartObject
    {
        $this->record('head');

        return $this->objects[$key] ?? null;
    }

    public function receive(UploadSession $session, array $parts): void
    {
        $this->uploads[$session->metadata['multipart']['uploadId']]['parts'] = $parts;
    }
}

beforeEach(function (): void {
    $schema = DB::connection()->getSchemaBuilder();
    $schema->dropIfExists('s3_upload_parts');
    $schema->dropIfExists('s3_upload_sessions');
    UploadSessionSchema::create($schema, 's3_');
    $this->repo = new DatabaseUploadSessionRepository(DB::connection(), 's3_');
    $this->client = new S3MultipartFakeClient;
    $this->scope = new UploadScope('user-1', 'tenant-1', 'gallery', 'draft-1');
    $this->now = new DateTimeImmutable('2026-11-04T10:00:00Z');
    $this->policy = new MultipartPolicy('private-bucket', 'media', partBytes: 5242880, operationSeconds: 30);
    $this->service = new MultipartService($this->repo, $this->client, $this->policy, fn (): DateTimeImmutable => $this->now);
});

it('keeps keys server owned and renews only bounded authorized signatures', function (): void {
    $session = $this->service->start($this->scope, 'photo.jpg', 5242882);
    expect($session->path)->toBe('flex-upload-sessions/'.$session->id.'/source')
        ->and($session->snapshot())->not->toHaveKeys(['path', 'disk', 'metadata']);
    $first = $this->service->signParts($this->scope, $session->id, [1, 2]);
    expect(array_column($first, 'bytes'))->toBe([5242880, 2]);
    $this->now = $this->now->modify('+301 seconds');
    $second = $this->service->signParts($this->scope, $session->id, [2]);
    expect($second[0]['url'])->not->toBe($first[1]['url']);
    expect(fn () => $this->service->signParts(new UploadScope('other', 'tenant-1', 'gallery', 'draft-1'), $session->id, [1]))->toThrow(MediaFailure::class)
        ->and(fn () => $this->service->signParts($this->scope, $session->id, [3]))->toThrow(MediaFailure::class)
        ->and(fn () => $this->service->signParts($this->scope, $session->id, [1, 1]))->toThrow(MediaFailure::class)
        ->and(fn () => $this->service->signParts($this->scope, $session->id, range(1, 33)))->toThrow(MediaFailure::class);
    $this->now = $session->expiresAt;
    expect(fn () => $this->service->signParts($this->scope, $session->id, [1]))->toThrow(MediaFailure::class);
});

it('reconciles every provider page and completes idempotently with opaque ETags', function (): void {
    $session = $this->service->start($this->scope, 'movie.mp4', 5242882);
    $parts = [new UploadPart(1, 5242880, 'not-an-md5'), new UploadPart(2, 2, 'another-etag')];
    $this->client->receive($session, $parts);
    expect($this->service->reconcile($this->scope, $session->id))->toEqual($parts);
    $done = $this->service->complete($this->scope, $session->id);
    expect($done->status)->toBe('completed')->and($done->offset)->toBe(5242882)
        ->and($done->receipt['requiresInspection'])->toBeTrue()
        ->and($done->receipt['etag'])->toBe('opaque-multipart-etag-2')
        ->and($this->repo->parts($this->scope, $session->id))->toEqual($parts)
        ->and($this->client->calls)->toContain('list:1');
    $again = $this->service->complete($this->scope, $session->id);
    expect($again->receipt)->toBe($done->receipt)->and(array_count_values($this->client->calls)['complete'])->toBe(1);
    expect(fn () => $this->service->abort($this->scope, $session->id))->toThrow(MediaFailure::class);
});

it('rejects truncated pagination loops and incorrect authoritative part lengths', function (): void {
    $session = $this->service->start($this->scope, 'movie.mp4', 5242882);
    $this->client->receive($session, [new UploadPart(1, 5242880, 'first'), new UploadPart(2, 2, 'second')]);
    $this->client->badCursor = true;
    expect(fn () => $this->service->reconcile($this->scope, $session->id))->toThrow(MediaFailure::class);
    $this->client->badCursor = false;
    $this->client->receive($session, [new UploadPart(1, 5242880, 'first'), new UploadPart(2, 1, 'second')]);
    expect(fn () => $this->service->complete($this->scope, $session->id))->toThrow(MediaFailure::class)
        ->and($this->repo->find($this->scope, $session->id)->status)->toBe('uploading')
        ->and($this->client->calls)->not->toContain('complete');
});

it('preserves uploadability when a client completes before every part reaches storage', function (): void {
    $session = $this->service->start($this->scope, 'movie.mp4', 5242882);
    $this->client->receive($session, [new UploadPart(1, 5242880, 'first')]);
    expect(fn () => $this->service->complete($this->scope, $session->id))->toThrow(MediaFailure::class)
        ->and($this->repo->find($this->scope, $session->id)->status)->toBe('uploading');
    expect($this->service->signParts($this->scope, $session->id, [2]))->toHaveCount(1);
});

it('recovers a lost Complete response by checking private provenance and actual object size', function (): void {
    $session = $this->service->start($this->scope, 'movie.mp4', 2);
    $this->client->receive($session, [new UploadPart(1, 2, 'opaque')]);
    $this->client->loseCompleteResponse = true;
    expect($this->service->complete($this->scope, $session->id)->status)->toBe('completed');
});

it('never changes uncertain completion into abort and can reconcile a later object', function (): void {
    $session = $this->service->start($this->scope, 'movie.mp4', 2);
    $this->client->receive($session, [new UploadPart(1, 2, 'opaque')]);
    $this->client->completeWithoutObject = true;
    expect(fn () => $this->service->complete($this->scope, $session->id))->toThrow(MediaFailure::class)
        ->and(fn () => $this->service->abort($this->scope, $session->id))->toThrow(MediaFailure::class)
        ->and($this->repo->find($this->scope, $session->id)->status)->toBe('completing')
        ->and($this->client->calls)->not->toContain('abort');
    $this->now = $this->now->modify('+31 seconds');
    expect(fn () => $this->service->abort($this->scope, $session->id))->toThrow(MediaFailure::class);
    $this->client->completeWithoutObject = false;
    expect($this->service->complete($this->scope, $session->id)->status)->toBe('completed');
});

it('blocks an abort arriving while Complete is remotely in flight', function (): void {
    $session = $this->service->start($this->scope, 'movie.mp4', 2);
    $this->client->receive($session, [new UploadPart(1, 2, 'opaque')]);
    $this->client->duringComplete = function () use ($session): void {
        expect(fn () => $this->service->abort($this->scope, $session->id))->toThrow(MediaFailure::class);
    };
    expect($this->service->complete($this->scope, $session->id)->status)->toBe('completed')
        ->and($this->client->calls)->not->toContain('abort');
});

it('fences a stale completion claimant before any remote completion', function (): void {
    $session = $this->service->start($this->scope, 'movie.mp4', 2);
    $this->client->receive($session, [new UploadPart(1, 2, 'opaque')]);
    $this->client->duringList = function () use ($session): void {
        $this->client->duringList = null;
        $this->repo->mutate($this->scope, $session->id, function (UploadSession $current): UploadSession {
            $metadata = $current->metadata;
            $metadata['multipart']['operation']['token'] = 'newer-claim';

            return $current->evolve(['metadata' => $metadata]);
        });
    };
    expect(fn () => $this->service->complete($this->scope, $session->id))->toThrow(MediaFailure::class)
        ->and($this->client->calls)->not->toContain('complete');
});

it('refuses an unrelated object even if its size is correct', function (): void {
    $session = $this->service->start($this->scope, 'movie.mp4', 2);
    $this->client->receive($session, [new UploadPart(1, 2, 'opaque')]);
    $this->client->completeWithoutObject = true;
    expect(fn () => $this->service->complete($this->scope, $session->id))->toThrow(MediaFailure::class);
    $this->client->objects[$session->path] = new MultipartObject(2, 'etag', ['flex-upload-session' => 'someone-else']);
    expect(fn () => $this->service->complete($this->scope, $session->id))->toThrow(MediaFailure::class)
        ->and($this->repo->find($this->scope, $session->id)->receipt)->toBeNull();
});

it('bounds abort cleanup and preserves retryable state until storage confirms removal', function (): void {
    $session = $this->service->start($this->scope, 'movie.mp4', 2);
    $this->client->abortRetains = 3;
    expect(fn () => $this->service->abort($this->scope, $session->id))->toThrow(MediaFailure::class)
        ->and(array_count_values($this->client->calls)['abort'])->toBe(3)
        ->and($this->repo->find($this->scope, $session->id)->status)->toBe('aborting');
    $this->now = $this->now->modify('+31 seconds');
    expect($this->service->abort($this->scope, $session->id)->status)->toBe('aborted')
        ->and($this->service->abort($this->scope, $session->id)->status)->toBe('aborted');
});

it('allows cleanup after expiry but prevents completion racing an in-flight abort', function (): void {
    $session = $this->service->start($this->scope, 'movie.mp4', 2);
    $this->now = $session->expiresAt->modify('+1 second');
    $this->client->duringAbort = function () use ($session): void {
        expect(fn () => $this->service->complete($this->scope, $session->id))->toThrow(MediaFailure::class);
    };
    expect($this->service->abort($this->scope, $session->id)->status)->toBe('aborted');
});

it('supports explicit AWS part SHA256 without pretending multipart ETags are content hashes', function (): void {
    $policy = new MultipartPolicy('private', 'media', sha256Parts: true);
    $service = new MultipartService($this->repo, $this->client, $policy, fn (): DateTimeImmutable => $this->now);
    $session = $service->start($this->scope, 'file.bin', 2);
    $checksum = base64_encode(hash('sha256', 'ok', true));
    expect(fn () => $service->signParts($this->scope, $session->id, [1]))->toThrow(MediaFailure::class)
        ->and(fn () => $service->signParts($this->scope, $session->id, [1], [1 => 'bad']))->toThrow(MediaFailure::class);
    expect($service->signParts($this->scope, $session->id, [1], [1 => $checksum])[0]['headers'])->toBe(['x-amz-checksum-sha256' => $checksum]);
    $this->client->receive($session, [new UploadPart(1, 2, 'opaque-not-md5', $checksum)]);
    expect($service->complete($this->scope, $session->id)->status)->toBe('completed');
    expect(fn () => new MultipartPolicy('private', 'media', provider: 'r2', sha256Parts: true))->toThrow(MediaFailure::class)
        ->and(fn () => new MultipartPolicy('private', 'media', provider: 'minio', sha256Parts: true))->toThrow(MediaFailure::class);
});

it('continues a previously claimed completion after session expiry without opening an abort race', function (): void {
    $session = $this->service->start($this->scope, 'movie.mp4', 2);
    $this->client->receive($session, [new UploadPart(1, 2, 'opaque')]);
    $this->client->completeWithoutObject = true;
    expect(fn () => $this->service->complete($this->scope, $session->id))->toThrow(MediaFailure::class);
    $this->now = $session->expiresAt->modify('+1 second');
    $this->client->completeWithoutObject = false;
    expect($this->service->complete($this->scope, $session->id)->status)->toBe('completed');
});

it('allows a newer claimant to finish the same intent and treats the older remote result idempotently', function (): void {
    $session = $this->service->start($this->scope, 'movie.mp4', 2);
    $this->client->receive($session, [new UploadPart(1, 2, 'opaque')]);
    $this->client->duringComplete = function () use ($session): void {
        $this->client->duringComplete = null;
        $this->now = $this->now->modify('+31 seconds');
        expect($this->service->complete($this->scope, $session->id)->status)->toBe('completed');
    };
    expect($this->service->complete($this->scope, $session->id)->status)->toBe('completed')
        ->and($this->client->calls)->not->toContain('abort');
});

it('rejects another transport policy and enforces actual count and size boundaries before allocation', function (): void {
    $session = $this->service->start($this->scope, 'movie.mp4', 2);
    $different = new MultipartService($this->repo, $this->client, new MultipartPolicy('other-bucket', 'media'));
    expect(fn () => $different->signParts($this->scope, $session->id, [1]))->toThrow(MediaFailure::class)
        ->and(fn () => $this->service->start($this->scope, 'movie.mp4', 0))->toThrow(MediaFailure::class)
        ->and(fn () => $this->service->start($this->scope, '../movie.mp4', 1))->toThrow(MediaFailure::class)
        ->and(fn () => $this->service->start($this->scope, 'movie.mp4', $this->policy->maxBytes + 1))->toThrow(MediaFailure::class)
        ->and(fn () => $this->service->signParts($this->scope, $session->id, ['1']))->toThrow(MediaFailure::class);
    $policy = new MultipartPolicy('b', 'media', partBytes: 5242880, maxBytes: 20000000, maxParts: 2);
    expect($policy->partSize(15000000))->toBe(7500000);
});

it('checks expiry inside the atomic completion claim as well as before it', function (): void {
    $session = $this->service->start($this->scope, 'movie.mp4', 2);
    $this->client->receive($session, [new UploadPart(1, 2, 'opaque')]);
    $calls = 0;
    $clock = function () use (&$calls, $session): DateTimeImmutable {
        return ++$calls === 1 ? $this->now : $session->expiresAt;
    };
    $service = new MultipartService($this->repo, $this->client, $this->policy, $clock);
    expect(fn () => $service->complete($this->scope, $session->id))->toThrow(MediaFailure::class)
        ->and($this->repo->find($this->scope, $session->id)->status)->toBe('uploading')
        ->and($this->client->calls)->not->toContain('complete');
});

it('fences cancellation while provider creation is in flight and aborts the late upload ID', function (): void {
    $createdId = null;
    $this->client->duringCreate = function (string $id) use (&$createdId): void {
        $createdId = $id;
        expect($this->service->abort($this->scope, $id)->status)->toBe('aborted');
    };
    expect(fn () => $this->service->start($this->scope, 'movie.mp4', 2))->toThrow(MediaFailure::class)
        ->and($this->repo->find($this->scope, $createdId)->status)->toBe('aborted')
        ->and($this->client->uploads)->toBe([])
        ->and($this->client->calls)->toContain('abort');
});
