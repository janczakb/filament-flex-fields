<?php

declare(strict_types=1);

use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaFailure;
use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\ImageEditCandidate;
use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\ImageEditSessionStore;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

beforeEach(function (): void {
    request()->setLaravelSession(app('session.store'));
    Storage::fake('local');
    config()->set('livewire.temporary_file_upload.disk', 'local');
    $this->store = app(ImageEditSessionStore::class);
    $this->scope = ['session' => 'one', 'actor' => 4, 'field' => 'gallery', 'source' => 'original.png'];
    $this->image = new ImageEditCandidate('original.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLbtAAAAABJRU5ErkJggg=='));
});

it('keeps edits private and removes all rejected candidates when the workspace closes', function (): void {
    $workspace = $this->store->create($this->scope);
    $first = $this->store->stage($workspace, $this->scope, $this->image);
    $second = $this->store->stage($workspace, $this->scope, $this->image);
    expect($first->token)->not->toBe($second->token);
    $files = FileUploadConfiguration::storage()->files(FileUploadConfiguration::path('', false));
    expect(array_filter($files, fn ($file) => str_contains($file, 'fff-ai-')))->toHaveCount(5);
    $this->store->discard($workspace, $this->scope);
    $files = FileUploadConfiguration::storage()->files(FileUploadConfiguration::path('', false));
    expect($files)->toHaveCount(1);
    expect(fn () => $this->store->stage($workspace, $this->scope, $this->image))->toThrow(MediaFailure::class);
    $this->store->discard($workspace, $this->scope); // Repeated close is harmless.
});

it('preserves only the accepted temporary upload without writing permanent media', function (): void {
    $workspace = $this->store->create($this->scope);
    $selected = $this->store->stage($workspace, $this->scope, $this->image);
    $this->store->stage($workspace, $this->scope, $this->image);
    $accepted = null;
    $this->store->accept($workspace, $this->scope, $selected->token, function (TemporaryUploadedFile $file) use (&$accepted): void {
        $accepted = $file;
    });
    expect($accepted)->toBeInstanceOf(TemporaryUploadedFile::class)
        ->and($accepted->exists())->toBeTrue();
    $this->store->discard($workspace, $this->scope);
    $this->travel(31)->minutes();
    expect($this->store->prune())->toBe(1)->and($accepted->exists())->toBeTrue();
    expect(FileUploadConfiguration::storage()->files(FileUploadConfiguration::path('', false)))->toHaveCount(2);
});

it('rejects foreign owners, changed source identities and cross-workspace candidates', function (): void {
    $one = $this->store->create($this->scope);
    $two = $this->store->create($this->scope);
    $candidate = $this->store->stage($one, $this->scope, $this->image);
    foreach (['actor' => 8, 'session' => 'foreign', 'source' => 'changed.png'] as $key => $value) {
        expect(fn () => $this->store->discard($one, [...$this->scope, $key => $value]))->toThrow(MediaFailure::class);
    }
    $called = false;
    expect(fn () => $this->store->accept($two, $this->scope, $candidate->token, function () use (&$called): void {
        $called = true;
    }))->toThrow(MediaFailure::class);
    expect($called)->toBeFalse();
});

it('expires abandoned edits and never revives them when a slow generator finishes', function (): void {
    $workspace = $this->store->create($this->scope);
    $this->store->stage($workspace, $this->scope, $this->image);
    $this->travel(31)->minutes();
    expect(fn () => $this->store->assertOpen($workspace, $this->scope))->toThrow(MediaFailure::class);
    expect($this->store->prune())->toBe(1);
    expect(FileUploadConfiguration::storage()->allFiles())->toBe([]);
    expect(fn () => $this->store->stage($workspace, $this->scope, $this->image))->toThrow(MediaFailure::class);
});

it('cannot prune a selected draft if an acceptance callback fails after touching the form', function (): void {
    $workspace = $this->store->create($this->scope);
    $candidate = $this->store->stage($workspace, $this->scope, $this->image);
    $accepted = null;
    expect(function () use ($workspace, $candidate, &$accepted): void {
        $this->store->accept($workspace, $this->scope, $candidate->token, function ($file) use (&$accepted): void {
            $accepted = $file;
            throw new RuntimeException('after-update listener failed');
        });
    })->toThrow(RuntimeException::class);
    $this->travel(31)->minutes();
    $this->store->prune();
    expect($accepted->exists())->toBeTrue();
});

it('cancels from an independent request using a session-bound token while blocking another session', function (): void {
    $workspace = $this->store->create($this->scope);
    $this->store->stage($workspace, $this->scope, $this->image);
    $session = request()->session();
    $originalId = $session->getId();
    $session->setId(str_repeat('x', 40));
    expect(fn () => $this->store->discardForSession($workspace))->toThrow(MediaFailure::class);
    $session->setId($originalId);
    $this->store->discardForSession($workspace);
    expect(fn () => $this->store->stage($workspace, $this->scope, $this->image))->toThrow(MediaFailure::class);
});
