<?php

declare(strict_types=1);

use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaFailure;
use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaPolicy;
use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaWrite;
use Bjanczak\FilamentFlexFields\Support\Media\MediaCaptureState;
use Bjanczak\FilamentFlexFields\Support\Media\MediaOs;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\DatabaseUploadSessionRepository;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\LocalResumableUploads;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\LocalUploadOptions;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\UploadChecksum;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\UploadPart;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\UploadScope;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\UploadSessionSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->root = sys_get_temp_dir().'/fff-resumable-test-'.Str::uuid();
    UploadSessionSchema::create(DB::connection()->getSchemaBuilder());
    $this->repo = new DatabaseUploadSessionRepository(DB::connection());
    $this->scope = new UploadScope('user:1', 'tenant:1', 'gallery', 'draft:1');
    $this->uploads = new LocalResumableUploads($this->repo, app(MediaOs::class), new LocalUploadOptions($this->root, maxChunkBytes: 4));
    $this->body = static function (string $value) {
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $value);
        rewind($stream);

        return $stream;
    };
});

afterEach(function (): void {
    foreach (glob($this->root.'/*') ?: [] as $path) {
        unlink($path);
    }
    if (is_dir($this->root)) {
        rmdir($this->root);
    }
});

it('streams bounded chunks with authoritative offsets and stages inspected bytes without permanent persistence', function (): void {
    $session = $this->uploads->create($this->scope, 'brief.txt', 7);
    $a = ($this->body)('abc');
    $b = ($this->body)('defg');
    try {
        $first = $this->uploads->append($this->scope, $session->id, 0, $a, 3, new UploadChecksum('sha256', hash('sha256', 'abc', true)));
        expect($first->offset)->toBe(3)->and($first->status)->toBe('uploading');
        $last = $this->uploads->append($this->scope, $session->id, 3, $b, 4);
        expect($last->offset)->toBe(7)->and($last->status)->toBe('uploaded');
        $staged = $this->uploads->complete($this->scope, $session->id, new MediaWrite(policy: new MediaPolicy(mimeTypes: ['text/plain'])));
        $stream = $staged->open();
        expect(stream_get_contents($stream))->toBe('abcdefg');
        fclose($stream);
        expect($staged->descriptor->sha256)->toBe(hash('sha256', 'abcdefg'))
            ->and($this->repo->find($this->scope, $session->id)->receipt)->toBeNull()
            ->and($this->uploads->complete($this->scope, $session->id, new MediaWrite)->descriptor)->toEqual($staged->descriptor)
            ->and($session->snapshot())->not->toHaveKeys(['path', 'scopeKey', 'metadata']);
    } finally {
        fclose($a);
        fclose($b);
    }
});

it('rejects crossed owner tenant field and draft identities without exposing source bytes', function (): void {
    $session = $this->uploads->create($this->scope, 'brief.txt', 3);
    foreach ([['other', 'tenant:1', 'gallery', 'draft:1'], ['user:1', 'other', 'gallery', 'draft:1'],
        ['user:1', 'tenant:1', 'other', 'draft:1'], ['user:1', 'tenant:1', 'gallery', 'other']] as $parts) {
        expect(fn () => $this->uploads->retrieveOwnedSession(new UploadScope(...$parts), $session->id))->toThrow(MediaFailure::class, 'unavailable');
    }
});

it('does not modify bytes on checksum mismatch short overlong or oversized input', function (): void {
    $session = $this->uploads->create($this->scope, 'brief.txt', 4);
    foreach ([['abc', 3, new UploadChecksum('sha1', hash('sha1', 'bad', true))], ['ab', 3, null], ['abcd', 3, null], ['abcde', 5, null]] as [$bytes, $length, $checksum]) {
        $stream = ($this->body)($bytes);
        try {
            expect(fn () => $this->uploads->append($this->scope, $session->id, 0, $stream, $length, $checksum))->toThrow(MediaFailure::class);
            expect($this->repo->find($this->scope, $session->id)->offset)->toBe(0)->and(file_get_contents($this->root.'/'.$session->path))->toBe('');
        } finally {
            fclose($stream);
        }
    }
});

it('rejects duplicated offsets and recovers a disk tail left by an interrupted database commit', function (): void {
    $session = $this->uploads->create($this->scope, 'brief.txt', 6);
    $stream = ($this->body)('abc');
    $this->uploads->append($this->scope, $session->id, 0, $stream, 3);
    fclose($stream);
    file_put_contents($this->root.'/'.$session->path, 'uncommitted', FILE_APPEND);
    $stream = ($this->body)('def');
    expect(fn () => $this->uploads->append($this->scope, $session->id, 0, $stream, 3))->toThrow(MediaFailure::class);
    rewind($stream);
    $this->uploads->append($this->scope, $session->id, 3, $stream, 3);
    fclose($stream);
    expect(file_get_contents($this->root.'/'.$session->path))->toBe('abcdef');
});

it('binds temporary attachment once and does not treat attachment as record acceptance', function (): void {
    $session = $this->uploads->create($this->scope, 'empty.txt', 0);
    $this->uploads->complete($this->scope, $session->id, new MediaWrite);
    $key = (string) Str::uuid();
    $first = $this->repo->bindTemporary($this->scope, $session->id, 'first.tmp', $key);
    $second = $this->repo->bindTemporary($this->scope, $session->id, 'second.tmp', (string) Str::uuid());
    expect($second->metadata['temporary'])->toBe($first->metadata['temporary'])->and($second->status)->toBe('staged');
    expect(fn () => $this->repo->bindTemporary($this->scope, $session->id, '../bad', $key))->toThrow(InvalidArgumentException::class);
});

it('keeps expired or aborted sessions from being reused and protects accepted sources', function (): void {
    $expired = $this->uploads->create($this->scope, 'brief.txt', 3);
    $this->repo->mutate($this->scope, $expired->id, fn ($s) => $s->evolve(['expiresAt' => new DateTimeImmutable('-1 second')]));
    $stream = ($this->body)('abc');
    try {
        expect(fn () => $this->uploads->append($this->scope, $expired->id, 0, $stream, 3))->toThrow(MediaFailure::class, 'expired');
    } finally {
        fclose($stream);
    }
    expect($this->uploads->abort($this->scope, $expired->id)->status)->toBe('expired');
    expect($this->uploads->abort($this->scope, $expired->id)->status)->toBe('expired');
    $accepted = $this->uploads->create($this->scope, 'accepted.txt', 0);
    $this->repo->mutate($this->scope, $accepted->id, fn ($s) => $s->evolve(['status' => 'accepted']));
    expect(fn () => $this->uploads->abort($this->scope, $accepted->id))->toThrow(MediaFailure::class, 'Accepted');
    expect(file_exists($this->root.'/'.$accepted->path))->toBeTrue();
});

it('uses inspected MIME policy and allows an explicit verification retry after rejection', function (): void {
    $session = $this->uploads->create($this->scope, 'fake.png', 3);
    $stream = ($this->body)('abc');
    $this->uploads->append($this->scope, $session->id, 0, $stream, 3);
    fclose($stream);
    expect(fn () => $this->uploads->complete($this->scope, $session->id, new MediaWrite(policy: new MediaPolicy(mimeTypes: ['image/png']))))->toThrow(MediaFailure::class);
    expect($this->repo->find($this->scope, $session->id)->status)->toBe('failed');
    expect($this->uploads->complete($this->scope, $session->id, new MediaWrite)->descriptor->mimeType)->toBe('text/plain');
});

it('locks immutable part records and atomically reconciles only the active completion revision', function (): void {
    $session = $this->uploads->create($this->scope, 'brief.txt', 3);
    $this->repo->putPart($this->scope, $session->id, new UploadPart(1, 3, 'old'));
    expect(fn () => $this->repo->putPart($this->scope, $session->id, new UploadPart(1, 3, 'new')))->toThrow(MediaFailure::class);
    $claimed = $this->repo->mutate($this->scope, $session->id, fn ($s) => $s->evolve(['status' => 'completing']));
    expect(fn () => $this->repo->replaceParts($this->scope, $session->id, [new UploadPart(1, 3, 'new')], $claimed->revision - 1))->toThrow(MediaFailure::class);
    $this->repo->replaceParts($this->scope, $session->id, [new UploadPart(1, 3, 'new')], $claimed->revision);
    expect($this->repo->parts($this->scope, $session->id)[0]->etag)->toBe('new');
});

it('fences stale inspection results without overwriting a newer verification operation', function (): void {
    $session = $this->uploads->create($this->scope, 'empty.txt', 0);
    $hooks = app(MediaCaptureState::class);
    $hooks->virusScanCallback = function () use ($session): bool {
        $this->repo->mutate($this->scope, $session->id, fn ($s) => $s->evolve(['metadata' => [...$s->metadata,
            'verification' => ['token' => 'new-owner', 'startedAt' => time()]]]));

        return true;
    };
    try {
        expect(fn () => $this->uploads->complete($this->scope, $session->id, new MediaWrite))->toThrow(MediaFailure::class, 'superseded');
        $current = $this->repo->find($this->scope, $session->id);
        expect($current->status)->toBe('verifying')->and($current->metadata['verification']['token'])->toBe('new-owner');
    } finally {
        $hooks->virusScanCallback = null;
    }
});

it('recovers abandoned verification using a new fenced operation but never reopens aborted uploads', function (): void {
    $session = $this->uploads->create($this->scope, 'empty.txt', 0);
    $this->repo->mutate($this->scope, $session->id, fn ($s) => $s->evolve(['status' => 'verifying',
        'metadata' => [...$s->metadata, 'verification' => ['token' => 'old', 'startedAt' => time() - 400]]]));
    expect($this->uploads->complete($this->scope, $session->id, new MediaWrite)->descriptor->bytes)->toBe(0);
    $this->uploads->abort($this->scope, $session->id);
    expect(fn () => $this->uploads->complete($this->scope, $session->id, new MediaWrite))->toThrow(MediaFailure::class);
});

it('stores expiry instants in UTC independently of PHP timezone and supports separate table prefixes', function (): void {
    $session = $this->uploads->create($this->scope, 'empty.txt', 0);
    $expiry = new DateTimeImmutable('2030-01-02T03:04:05+05:30');
    $this->repo->mutate($this->scope, $session->id, fn ($s) => $s->evolve(['expiresAt' => $expiry]));
    $zone = date_default_timezone_get();
    date_default_timezone_set('Pacific/Honolulu');
    try {
        expect($this->repo->find($this->scope, $session->id)->expiresAt->getTimestamp())->toBe($expiry->getTimestamp());
    } finally {
        date_default_timezone_set($zone);
    }
    UploadSessionSchema::create(DB::connection()->getSchemaBuilder(), 'other_');
    $other = new DatabaseUploadSessionRepository(DB::connection(), 'other_');
    expect(fn () => $other->find($this->scope, $session->id))->toThrow(MediaFailure::class);
});

it('refuses to bind expired staged sessions inside the atomic repository operation', function (): void {
    $session = $this->uploads->create($this->scope, 'empty.txt', 0);
    $this->uploads->complete($this->scope, $session->id, new MediaWrite);
    $this->repo->mutate($this->scope, $session->id, fn ($s) => $s->evolve(['expiresAt' => new DateTimeImmutable('-1 second')]));
    expect(fn () => $this->repo->bindTemporary($this->scope, $session->id, 'file.tmp', (string) Str::uuid()))->toThrow(MediaFailure::class);
});

it('fails quickly when another writer owns the file lock and inspects outside SQL transactions', function (): void {
    $session = $this->uploads->create($this->scope, 'brief.txt', 3);
    $lock = fopen($this->root.'/'.$session->path, 'r+b');
    flock($lock, LOCK_EX);
    $stream = ($this->body)('abc');
    try {
        expect(fn () => $this->uploads->append($this->scope, $session->id, 0, $stream, 3))->toThrow(MediaFailure::class, 'busy');
        expect($this->repo->find($this->scope, $session->id)->offset)->toBe(0);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
        rewind($stream);
    }
    $this->uploads->append($this->scope, $session->id, 0, $stream, 3);
    fclose($stream);
    $hooks = app(MediaCaptureState::class);
    $hooks->virusScanCallback = function (): bool {
        expect(DB::connection()->transactionLevel())->toBe(0);

        return true;
    };
    try {
        $this->uploads->complete($this->scope, $session->id, new MediaWrite);
    } finally {
        $hooks->virusScanCallback = null;
    }
    expect(fileperms($this->root.'/'.$session->path) & 0777)->toBe(0600);
});
