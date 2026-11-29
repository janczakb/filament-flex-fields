<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Filament\Forms\Components\Concerns\FlexFileUpload;

use Bjanczak\FilamentFlexFields\Support\FileUpload\Avatar\AvatarCollection;
use Bjanczak\FilamentFlexFields\Support\FileUpload\Avatar\AvatarGallery;
use Bjanczak\FilamentFlexFields\Support\FileUpload\Avatar\AvatarOption;
use Bjanczak\FilamentFlexFields\Support\FileUpload\Media\Events\UploadNotifications;
use Bjanczak\FilamentFlexFields\Support\Translations;
use Closure;
use Filament\Forms\Components\BaseFileUpload;
use Filament\Support\Components\Attributes\ExposedLivewireMethod;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Renderless;
use Throwable;

/** @mixin BaseFileUpload */
trait FlexFileUploadAvatarGallery
{
    protected AvatarGallery|bool|Closure|null $flexAvatarGallery = null;

    public function avatarGallery(AvatarGallery|bool|Closure|null $gallery = true): static
    {
        $this->flexAvatarGallery = $gallery;

        return $this;
    }

    public function getAvatarGallery(): ?AvatarGallery
    {
        if (! $this->isAvatar() || $this->isMultiple()) {
            return null;
        }
        $gallery = $this->evaluate($this->flexAvatarGallery);

        return $gallery === true ? AvatarGallery::defaults() : ($gallery instanceof AvatarGallery ? $gallery : null);
    }

    /** @return array<string, mixed>|null */
    public function getAvatarGalleryConfiguration(): ?array
    {
        $gallery = $this->getAvatarGallery();
        if ($gallery === null) {
            return null;
        }
        $labels = [];
        foreach (['open', 'title', 'close', 'cancel', 'use', 'loading', 'empty', 'error', 'retry', 'previous', 'next', 'more'] as $key) {
            $labels[$key] = Translations::get('filament-flex-fields::default.file_upload.avatar_gallery.'.$key);
        }

        return [...$gallery->toArray(), 'labels' => [...$labels, ...$gallery->labels]];
    }

    /** @return array{items: list<array<string, mixed>>, nextCursor: ?string} */
    #[ExposedLivewireMethod]
    #[Renderless]
    public function getAvatarGalleryPage(string $collection, ?string $cursor = null): array
    {
        [$gallery, $source] = $this->authorizeAvatarCollection($collection);
        if ($cursor !== null && strlen($cursor) > 2048) {
            throw $this->avatarGalleryFailure();
        }
        try {
            $page = $source->provider->page($cursor, $gallery->pageSize);
            if (count($page->items) > $gallery->pageSize) {
                throw $this->avatarGalleryFailure();
            }

            return ['items' => array_map(fn (AvatarOption $item): array => [...$item->toArray(),
                'token' => $item->disabled ? null : $this->avatarGalleryToken($collection, $item->id)], $page->items), 'nextCursor' => $page->nextCursor];
        } catch (Throwable $error) {
            UploadNotifications::report($error);
            throw $this->avatarGalleryFailure();
        }
    }

    /**
     * @param  list<array{id: string, token: string}>  $items
     * @return array<string, array<string, string>|null>
     */
    #[ExposedLivewireMethod]
    #[Renderless]
    public function getAvatarGalleryPreviews(string $collection, array $items): array
    {
        [$gallery, $source] = $this->authorizeAvatarCollection($collection);
        if (! array_is_list($items) || count($items) > 8) {
            throw $this->avatarGalleryFailure();
        }
        $results = [];
        $remaining = 2097152;
        foreach ($items as $item) {
            if (! is_array($item) || ! is_string($item['id'] ?? null) || ! is_string($item['token'] ?? null)) {
                throw $this->avatarGalleryFailure();
            }
            $this->verifyAvatarGalleryToken($collection, $item['id'], $item['token']);
            try {
                $payload = $source->provider->image($item['id'])?->preview(min(intdiv($remaining * 3, 4), $gallery->previewMaxBytes));
                $remaining -= isset($payload['base64']) ? strlen($payload['base64']) : 0;
                $results[$item['id']] = $payload;
            } catch (Throwable $error) {
                UploadNotifications::report($error);
                $results[$item['id']] = null;
            }
            if ($remaining < 1024) {
                break;
            }
        }

        return $results;
    }

    /** @return array{name: string, type: string, base64: string} */
    #[ExposedLivewireMethod]
    #[Renderless]
    public function getAvatarGallerySelection(string $collection, string $id, string $token): array
    {
        [, $source] = $this->authorizeAvatarCollection($collection);
        $this->verifyAvatarGalleryToken($collection, $id, $token);
        try {
            $image = $source->provider->image($id);
            if ($image === null) {
                throw $this->avatarGalleryFailure();
            }

            return $image->selection(min(16777216, ($this->getMaxSize() ?? 5120) * 1024));
        } catch (Throwable $error) {
            UploadNotifications::report($error);
            throw $this->avatarGalleryFailure();
        }
    }

    /** @return array{AvatarGallery, AvatarCollection} */
    private function authorizeAvatarCollection(string $id): array
    {
        $gallery = $this->getAvatarGallery();
        $collection = $gallery?->collection($id);
        if ($this->isDisabled() || $gallery === null || $collection === null) {
            throw $this->avatarGalleryFailure();
        }

        return [$gallery, $collection];
    }

    private function avatarGalleryToken(string $collection, string $id): string
    {
        return hash_hmac('sha256', json_encode([$this->getKey(), $collection, $id], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    private function verifyAvatarGalleryToken(string $collection, string $id, string $token): void
    {
        if ($id === '' || strlen($id) > 256 || strlen($token) !== 64 || ! hash_equals($this->avatarGalleryToken($collection, $id), $token)) {
            throw $this->avatarGalleryFailure();
        }
    }

    private function avatarGalleryFailure(): ValidationException
    {
        return ValidationException::withMessages([$this->getStatePath() => Translations::get('filament-flex-fields::default.file_upload.avatar_gallery.error')]);
    }
}
