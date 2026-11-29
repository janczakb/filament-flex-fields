<?php

declare(strict_types=1);

use Bjanczak\FilamentFlexFields\Console\PruneResumableUploadsCommand;
use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaFailure;
use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaWrite;
use Bjanczak\FilamentFlexFields\Support\Media\MediaCaptureState;
use Bjanczak\FilamentFlexFields\Support\Media\MediaOs;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\DatabaseUploadSessionRepository;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\LocalResumableUploads;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\LocalUploadOptions;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\Retention\LocalUploadRetention;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\Retention\SqlLocalUploadRetentionRepository;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\UploadScope;
use Bjanczak\FilamentFlexFields\Support\Media\Uploads\UploadSessionSchema;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->root = sys_get_temp_dir().'/fff-retention-'.Str::uuid();
    mkdir($this->root, 0700);
    $this->uploadOptions = new LocalUploadOptions($this->root);
    UploadSessionSchema::create(DB::connection()->getSchemaBuilder());
    $this->sessions = new DatabaseUploadSessionRepository(DB::connection());
    $this->scope = new UploadScope('owner', 'tenant', 'field', 'draft');
    $this->uploads = new LocalResumableUploads($this->sessions, app(MediaOs::class), $this->uploadOptions);
    $this->maintenance = new SqlLocalUploadRetentionRepository(DB::connection());
    $this->retention = new LocalUploadRetention($this->maintenance, $this->uploadOptions, enabled: true);
    $this->expired = function (string $status = 'uploaded') {
        $session = $this->uploads->create($this->scope, 'brief.txt', 0);

        return $this->sessions->mutate($this->scope, $session->id, fn ($s) => $s->evolve([
            'status' => $status, 'expiresAt' => new DateTimeImmutable('-1 hour'),
        ]));
    };
});

afterEach(function (): void {
    foreach (glob($this->root.'/*') ?: [] as $path) {
        if (is_file($path) || is_link($path)) {
            unlink($path);
        }
    }
    rmdir($this->root);
});

it('does zero queries when disabled and bounds every batch before touching storage', function (): void {
    DB::connection()->enableQueryLog();
    DB::connection()->flushQueryLog();
    $disabled = new LocalUploadRetention($this->maintenance, $this->uploadOptions);
    expect(fn () => $disabled->run())->toThrow(MediaFailure::class, 'disabled');
    expect(DB::connection()->getQueryLog())->toBe([]);
    expect(fn () => $this->retention->run(0))->toThrow(InvalidArgumentException::class);
    expect(fn () => $this->retention->run(1001))->toThrow(InvalidArgumentException::class);
    expect(DB::connection()->getQueryLog())->toBe([]);
});

it('prunes only expired unaccepted sources in the matching transport disk and root', function (): void {
    $expired = ($this->expired)();
    $accepted = ($this->expired)('accepted');
    $completed = ($this->expired)('completed');
    $fresh = $this->uploads->create($this->scope, 'fresh.txt', 0);
    $s3 = ($this->expired)();
    DB::table('fff_upload_sessions')->where('id', $s3->id)->update(['transport' => 's3-multipart']);
    $otherDisk = ($this->expired)();
    DB::table('fff_upload_sessions')->where('id', $otherDisk->id)->update(['disk' => 'other']);
    $otherRoot = ($this->expired)();
    DB::table('fff_upload_sessions')->where('id', $otherRoot->id)->update(['source_root_key' => hash('sha256', 'other')]);
    $report = $this->retention->run();
    expect($report->scanned)->toBe(1)->and($report->deleted)->toBe(1)->and($report->retry)->toBe(0);
    expect(file_exists($this->root.'/'.$expired->path))->toBeFalse();
    foreach ([$accepted, $completed, $fresh, $s3, $otherDisk, $otherRoot] as $protected) {
        expect(file_exists($this->root.'/'.$protected->path))->toBeTrue();
    }
    expect($this->retention->run()->scanned)->toBe(0);
});

it('enforces the batch limit and acknowledges already missing files without claiming accepted records', function (): void {
    $sessions = [($this->expired)(), ($this->expired)(), ($this->expired)()];
    unlink($this->root.'/'.$sessions[0]->path);
    $first = $this->retention->run(1);
    expect($first->scanned)->toBe(1);
    $rest = $this->retention->run(100);
    expect($rest->scanned)->toBe(2)->and($first->missing + $rest->missing)->toBe(1)
        ->and($first->deleted + $rest->deleted)->toBe(2);
});

it('retries failed unlink durably and rotates failures instead of starving untouched candidates', function (): void {
    $one = ($this->expired)();
    $two = ($this->expired)();
    $failed = new LocalUploadRetention($this->maintenance, $this->uploadOptions, enabled: true, unlink: static fn (): bool => false);
    $first = $failed->run(1);
    expect($first->retry)->toBe(1)->and($first->deleted)->toBe(0);
    $firstId = $first->issues[0]['id'];
    expect(DB::table('fff_upload_sessions')->where('id', $firstId)->value('source_deleted_at'))->toBeNull();
    $second = $failed->run(1);
    expect($second->issues[0]['id'])->not->toBe($firstId);
    expect($this->retention->run()->deleted)->toBe(2)->and($this->retention->run()->scanned)->toBe(0);
    expect(file_exists($this->root.'/'.$one->path))->toBeFalse()->and(file_exists($this->root.'/'.$two->path))->toBeFalse();
});

it('checks revision and expiry again in the atomic claim', function (): void {
    $session = ($this->expired)();
    $cutoff = new DateTimeImmutable;
    $candidate = $this->maintenance->candidates($this->uploadOptions, $cutoff, 1)[0];
    $this->sessions->mutate($this->scope, $session->id, fn ($s) => $s->evolve(['status' => 'accepted']));
    expect($this->maintenance->claim($candidate, $cutoff))->toBeNull()->and(file_exists($this->root.'/'.$session->path))->toBeTrue();
    $second = ($this->expired)();
    $candidate = $this->maintenance->candidates($this->uploadOptions, $cutoff, 1)[0];
    $this->sessions->mutate($this->scope, $second->id, fn ($s) => $s->evolve(['expiresAt' => new DateTimeImmutable('+1 day')]));
    expect($this->maintenance->claim($candidate, $cutoff))->toBeNull()->and(file_exists($this->root.'/'.$second->path))->toBeTrue();
});

it('holds no SQL transaction during unlink and fences verification which finishes after expiry', function (): void {
    $session = ($this->expired)();
    $inspected = false;
    $service = new LocalUploadRetention($this->maintenance, $this->uploadOptions, enabled: true,
        unlink: function (string $path) use ($session, &$inspected): bool {
            expect(DB::connection()->transactionLevel())->toBe(0)
                ->and($this->sessions->find($this->scope, $session->id)->status)->toBe('expired');
            $inspected = true;

            return unlink($path);
        });
    expect($service->run()->deleted)->toBe(1)->and($inspected)->toBeTrue();
    $inFlight = $this->uploads->create($this->scope, 'empty.txt', 0);
    $hooks = app(MediaCaptureState::class);
    $hooks->virusScanCallback = function () use ($inFlight): bool {
        $this->sessions->mutate($this->scope, $inFlight->id, fn ($s) => $s->evolve(['expiresAt' => new DateTimeImmutable('-1 second')]));
        expect($this->retention->run()->deleted)->toBe(1);

        return true;
    };
    try {
        expect(fn () => $this->uploads->complete($this->scope, $inFlight->id, new MediaWrite))->toThrow(MediaFailure::class);
        expect($this->sessions->find($this->scope, $inFlight->id)->status)->toBe('expired');
    } finally {
        $hooks->virusScanCallback = null;
    }
});

it('retries a source held by an active writer and never traverses symlinks or a hostile stored path', function (): void {
    $locked = ($this->expired)();
    $file = fopen($this->root.'/'.$locked->path, 'r+b');
    flock($file, LOCK_EX);
    try {
        expect($this->retention->run()->retry)->toBe(1)->and(file_exists($this->root.'/'.$locked->path))->toBeTrue();
    } finally {
        flock($file, LOCK_UN);
        fclose($file);
    }
    expect($this->retention->run()->deleted)->toBe(1);
    $target = tempnam(sys_get_temp_dir(), 'fff-retention-outside-');
    file_put_contents($target, 'protected');
    $linked = ($this->expired)();
    unlink($this->root.'/'.$linked->path);
    symlink($target, $this->root.'/'.$linked->path);
    $hostile = ($this->expired)();
    DB::table('fff_upload_sessions')->where('id', $hostile->id)->update(['path' => '../'.basename($target)]);
    try {
        $report = $this->retention->run();
        expect($report->invalid)->toBe(2)->and($report->deleted)->toBe(0)->and($report->retry)->toBe(2)
            ->and(file_get_contents($target))->toBe('protected')->and(is_link($this->root.'/'.$linked->path))->toBeTrue();
        expect(json_encode($report->toArray()))->not->toContain($this->root)->not->toContain($target);
    } finally {
        unlink($target);
    }
});

it('rejects hostile and invalid UTF8 filenames before allocating a row or source', function (): void {
    foreach (['../escape.jpg', 'folder/avatar.jpg', 'C:\\avatar.jpg', "invalid\xff.jpg"] as $name) {
        expect(fn () => $this->uploads->create($this->scope, $name, 0))->toThrow(str_contains($name, "\xff") ? InvalidArgumentException::class : MediaFailure::class);
    }
    expect(DB::table('fff_upload_sessions')->count())->toBe(0)->and(glob($this->root.'/*'))->toBe([]);
});

it('provides explicit CLI counts and returns failure while cleanup needs retry', function (): void {
    ($this->expired)();
    $service = new LocalUploadRetention($this->maintenance, $this->uploadOptions, enabled: true, unlink: static fn (): bool => false);
    app()->instance(LocalUploadRetention::class, $service);
    app(Kernel::class)->registerCommand(app(PruneResumableUploadsCommand::class));
    $this->artisan(PruneResumableUploadsCommand::class, ['--limit' => 1, '--json' => true])->assertFailed();
    $this->artisan(PruneResumableUploadsCommand::class, ['--limit' => 1001])->assertExitCode(2);
    app()->instance(LocalUploadRetention::class, $this->retention);
    $this->artisan(PruneResumableUploadsCommand::class)->expectsOutputToContain('deleted: 1')->assertSuccessful();
});

it('keeps the private root identity immutable and rejects another service root', function (): void {
    $session = ($this->expired)();
    expect(fn () => $this->sessions->mutate($this->scope, $session->id, fn ($s) => $s->evolve([
        'metadata' => [...$s->metadata, 'local' => ['rootKey' => hash('sha256', 'replacement')]],
    ])))->toThrow(InvalidArgumentException::class);
    expect(DB::table('fff_upload_sessions')->where('id', $session->id)->value('source_root_key'))->toBe($this->uploadOptions->rootKey());
    $other = new LocalResumableUploads($this->sessions, app(MediaOs::class), new LocalUploadOptions($this->root.'-other'));
    expect(fn () => $other->retrieveOwnedSession($this->scope, $session->id))->toThrow(MediaFailure::class);
    expect(file_exists($this->root.'/'.$session->path))->toBeTrue();
});
