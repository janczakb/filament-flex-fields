<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\ImageEditing;

use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaFailure;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Throwable;

/** Private, expiring editing workspaces. No image or prompt history is persisted to application models. */
final class ImageEditSessionStore
{
    private const PREFIX = 'fff-ai-workspace-';

    /** @param array<string, mixed> $scope */
    public function assertRoom(string $workspace, array $scope, int $count): void
    {
        $claim = $this->claim($workspace, $scope);
        $state = $this->read($claim['id']);
        if ($state['closed'] || $count < 1 || count($state['files']) + $count > 64) {
            throw new MediaFailure('image_edit_closed', 'This editing workspace is closed or full.');
        }
    }

    /** Release private worker input copies; accepted form drafts are no longer in this manifest.
     * @param  array<string, mixed>  $scope
     * @param  list<string>  $filenames
     */
    public function release(string $workspace, array $scope, array $filenames): void
    {
        $claim = $this->claim($workspace, $scope, allowExpired: true);
        $this->locked($claim['id'], function () use ($claim, $filenames): void {
            $state = $this->read($claim['id']);
            $remaining = [];
            foreach ($state['files'] as $filename) {
                if (! in_array($filename, $filenames, true) || ! $this->deleteFile($filename)) {
                    $remaining[] = $filename;
                }
            }
            $state['files'] = $remaining;
            $this->write($claim['id'], $state);
        });
    }

    /** @param array<string, mixed> $scope
     * @return array{token: string, filename: string}
     */
    public function stageInput(string $workspace, array $scope, ImageEditCandidate $input): array
    {
        $preview = $this->stage($workspace, $scope, $input);
        $claim = $this->claim($workspace, $scope);
        $file = app(ImageEditCandidateStore::class)->resolve((string) $preview->token, [...$scope, 'workspace' => $claim['id']]);

        return ['token' => (string) $preview->token, 'filename' => $file->getFilename()];
    }

    /** @param array<string, mixed> $scope */
    public function assertOpen(string $workspace, array $scope): void
    {
        $claim = $this->claim($workspace, $scope);
        if ($this->read($claim['id'])['closed']) {
            throw new MediaFailure('image_edit_closed', 'This editing workspace is closed.');
        }
    }

    /** Edit a selected result again without trusting a browser URL or external file path.
     * @param  array<string, mixed>  $scope
     */
    public function input(string $workspace, array $scope, string $token): ImageEditCandidate
    {
        $claim = $this->claim($workspace, $scope);
        $state = $this->read($claim['id']);
        if ($state['closed']) {
            throw new MediaFailure('image_edit_closed', 'This editing workspace is closed.');
        }
        $file = app(ImageEditCandidateStore::class)->resolve($token, [...$scope, 'workspace' => $claim['id']]);
        if (! in_array($file->getFilename(), $state['files'], true)) {
            throw new MediaFailure('image_edit_source', 'The selected version does not belong to this workspace.');
        }

        return ImageEditInput::read($file->readStream(), $file->getClientOriginalName());
    }

    /** @param array<string, mixed> $scope */
    public function create(array $scope): string
    {
        $claim = ['id' => Str::random(40), 'scope' => $this->scopeHash($scope), 'owner' => $this->sessionOwner(),
            'disk' => FileUploadConfiguration::disk(), 'expires' => now()->addMinutes(30)->getTimestamp()];
        $this->write($claim['id'], ['expires' => $claim['expires'], 'closed' => false, 'files' => []]);

        return Crypt::encryptString(json_encode($claim, JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $scope */
    public function stage(string $workspace, array $scope, ImageEditCandidate $candidate): ImageEditPreview
    {
        $claim = $this->claim($workspace, $scope);

        return $this->locked($claim['id'], function () use ($claim, $scope, $candidate): ImageEditPreview {
            $state = $this->read($claim['id']);
            if ($state['closed'] || count($state['files']) >= 64) {
                throw new MediaFailure('image_edit_closed', 'This editing workspace is closed or full.');
            }
            $store = app(ImageEditCandidateStore::class);
            $preview = $store->stage($candidate, [...$scope, 'workspace' => $claim['id']]);
            try {
                $file = $store->resolve((string) $preview->token, [...$scope, 'workspace' => $claim['id']]);
                $state['files'][] = $file->getFilename();
                $this->write($claim['id'], $state);
            } catch (Throwable $error) {
                if (isset($file)) {
                    $this->deleteFile($file->getFilename());
                }
                throw $error;
            }

            return $preview;
        });
    }

    /** Acceptance keeps only the selected temporary upload for the normal form-save pipeline.
     * @param  array<string, mixed>  $scope
     * @param  Closure(TemporaryUploadedFile): void  $accept
     */
    public function accept(string $workspace, array $scope, string $token, Closure $accept, ?Closure $validate = null): void
    {
        $claim = $this->claim($workspace, $scope);
        $this->locked($claim['id'], function () use ($claim, $scope, $token, $accept, $validate): void {
            $state = $this->read($claim['id']);
            if ($state['closed']) {
                throw new MediaFailure('image_edit_closed', 'This editing workspace is closed.');
            }
            $file = app(ImageEditCandidateStore::class)->resolve($token, [...$scope, 'workspace' => $claim['id']]);
            if (! in_array($file->getFilename(), $state['files'], true)) {
                throw new MediaFailure('image_edit_candidate_invalid', 'This candidate does not belong to the workspace.');
            }
            if ($validate !== null) {
                $validate($file);
            }
            // Remove ownership before pruning; a failed cleanup must never delete a selected draft.
            $remaining = array_values(array_diff($state['files'], [$file->getFilename()]));
            $state['files'] = $remaining;
            $state['closed'] = true;
            $this->write($claim['id'], $state);
            // Detach before application code: a partial callback failure must
            // never let pruning delete a file now referenced by a form.
            $accept($file);
            try {
                $this->clean($claim['id'], $state);
            } catch (Throwable) {
                // Acceptance already succeeded; scheduled cleanup retries the
                // remaining rejected candidates without undoing the form draft.
                report(new MediaFailure('image_edit_cleanup', 'Temporary image cleanup needs a retry.'));
            }
        });
    }

    /** @param array<string, mixed> $scope */
    public function discard(string $workspace, array $scope): void
    {
        $claim = $this->claim($workspace, $scope, allowExpired: true);
        $this->locked($claim['id'], function () use ($claim): void {
            $state = $this->read($claim['id']);
            $state['closed'] = true;
            $this->write($claim['id'], $state);
            $this->clean($claim['id'], $state);
        });
    }

    /** Separate from Livewire's request queue so closing can cancel a pending generation. */
    public function discardForSession(string $workspace): void
    {
        $claim = json_decode(Crypt::decryptString($workspace), true, 8, JSON_THROW_ON_ERROR);
        if (! is_array($claim) || ($claim['owner'] ?? null) !== $this->sessionOwner()
            || ($claim['disk'] ?? null) !== FileUploadConfiguration::disk()
            || ! is_string($claim['id'] ?? null) || ! preg_match('/^[a-zA-Z0-9]{40}$/D', $claim['id'])) {
            throw new MediaFailure('image_edit_workspace_invalid', 'The editing workspace is unavailable.');
        }
        $this->locked($claim['id'], function () use ($claim): void {
            $state = $this->read($claim['id']);
            $state['closed'] = true;
            $this->write($claim['id'], $state);
            $this->clean($claim['id'], $state);
        });
    }

    private function sessionOwner(): string
    {
        return hash('sha256', request()->session()->getId());
    }

    /** Explicit scheduled cleanup covers crashes, lost connections and abandoned browser tabs. */
    public function prune(int $limit = 100): int
    {
        if ($limit < 1 || $limit > 1000) {
            throw new \InvalidArgumentException('The cleanup limit must be between 1 and 1000.');
        }
        $count = 0;
        foreach (FileUploadConfiguration::storage()->files(FileUploadConfiguration::path('', false)) as $path) {
            if (! preg_match('/^'.self::PREFIX.'([a-zA-Z0-9]{40})\.json$/D', basename($path), $match)) {
                continue;
            }
            $id = $match[1];
            $this->locked($id, function () use ($id, &$count): void {
                $state = $this->read($id);
                if ($state['expires'] > now()->timestamp) {
                    return;
                }
                $state['closed'] = true;
                $this->write($id, $state);
                $this->clean($id, $state);
                FileUploadConfiguration::storage()->delete($this->path($id));
                $count++;
            });
            if ($count >= $limit) {
                break;
            }
        }

        return $count;
    }

    /** @param array{expires: int, closed: bool, files: list<string>} $state */
    private function clean(string $id, array $state): void
    {
        $remaining = [];
        foreach ($state['files'] as $filename) {
            if (! $this->deleteFile($filename)) {
                $remaining[] = $filename;
            }
        }
        $state['files'] = $remaining;
        $this->write($id, $state);
        if ($remaining !== []) {
            throw new MediaFailure('image_edit_cleanup', 'Temporary image cleanup will be retried.');
        }
    }

    private function deleteFile(string $filename): bool
    {
        if (! preg_match('/^fff-ai-[a-zA-Z0-9]{30}-meta[a-zA-Z0-9+_=]+-\.(jpg|png|webp)$/D', $filename)) {
            throw new MediaFailure('image_edit_workspace_invalid', 'Invalid temporary candidate identity.');
        }
        $path = FileUploadConfiguration::path($filename, false);
        $disk = FileUploadConfiguration::storage();
        $disk->delete([$path, $path.'.json']);

        return ! $disk->exists($path) && ! $disk->exists($path.'.json');
    }

    /** @param array<string, mixed> $scope
     * @return array{id: string, scope: string, disk: string, expires: int}
     */
    private function claim(string $token, array $scope, bool $allowExpired = false): array
    {
        $claim = strlen($token) < 2048 ? json_decode(Crypt::decryptString($token), true, 8, JSON_THROW_ON_ERROR) : null;
        if (! is_array($claim) || ! is_string($claim['id'] ?? null) || ! preg_match('/^[a-zA-Z0-9]{40}$/D', $claim['id'])
            || ($claim['scope'] ?? null) !== $this->scopeHash($scope) || ($claim['disk'] ?? null) !== FileUploadConfiguration::disk()
            || ! is_int($claim['expires'] ?? null) || (! $allowExpired && $claim['expires'] <= now()->timestamp)) {
            throw new MediaFailure('image_edit_workspace_invalid', 'The editing workspace is unavailable.');
        }

        return ['id' => $claim['id'], 'scope' => $claim['scope'], 'disk' => FileUploadConfiguration::disk(), 'expires' => $claim['expires']];
    }

    /** @return array{expires: int, closed: bool, files: list<string>} */
    private function read(string $id): array
    {
        $disk = FileUploadConfiguration::storage();
        $path = $this->path($id);
        $value = $disk->exists($path) && $disk->size($path) <= 32768 ? $disk->get($path) : null;
        $state = is_string($value) ? json_decode($value, true, 8, JSON_THROW_ON_ERROR) : null;
        if (! is_array($state) || ! is_int($state['expires'] ?? null) || ! is_bool($state['closed'] ?? null)
            || ! is_array($state['files'] ?? null) || ! array_is_list($state['files']) || count($state['files']) > 64) {
            throw new MediaFailure('image_edit_workspace_invalid', 'The editing workspace is unavailable.');
        }
        foreach ($state['files'] as $file) {
            if (! is_string($file)) {
                throw new MediaFailure('image_edit_workspace_invalid', 'Invalid workspace file identity.');
            }
        }

        return $state;
    }

    /** @param array{expires: int, closed: bool, files: list<string>} $state */
    private function write(string $id, array $state): void
    {
        if (! FileUploadConfiguration::storage()->put($this->path($id), json_encode($state, JSON_THROW_ON_ERROR), ['visibility' => 'private'])) {
            throw new MediaFailure('image_edit_workspace_write', 'The editing workspace could not be saved.');
        }
    }

    private function path(string $id): string
    {
        return FileUploadConfiguration::path(self::PREFIX.$id.'.json', false);
    }

    /** @template T
     * @param  Closure(): T  $operation
     * @return T
     */
    private function locked(string $id, Closure $operation): mixed
    {
        return Cache::lock('fff-ai-workspace:'.$id, 30)->block(5, $operation);
    }

    /** @param array<string, mixed> $scope */
    private function scopeHash(array $scope): string
    {
        return hash('sha256', json_encode($scope, JSON_THROW_ON_ERROR));
    }
}
