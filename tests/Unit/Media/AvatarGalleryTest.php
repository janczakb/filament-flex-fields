<?php

declare(strict_types=1);

use Bjanczak\FilamentFlexFields\Support\FileUpload\Avatar\AvatarCollection;
use Bjanczak\FilamentFlexFields\Support\FileUpload\Avatar\AvatarGallery;
use Bjanczak\FilamentFlexFields\Support\FileUpload\Avatar\AvatarImage;
use Bjanczak\FilamentFlexFields\Support\FileUpload\Avatar\AvatarOption;
use Bjanczak\FilamentFlexFields\Support\FileUpload\Avatar\AvatarPage;
use Bjanczak\FilamentFlexFields\Support\FileUpload\Avatar\FlexAvatarProvider;
use Illuminate\Support\Facades\Cache;

it('loads a bundled index lazily and shares the cached metadata across providers', function (): void {
    $memo = new ReflectionProperty(FlexAvatarProvider::class, 'catalogs');
    $memo->setValue(null, []);
    $keys = [];
    Cache::shouldReceive('remember')->once()->withArgs(function (string $key, int $ttl) use (&$keys): bool {
        $keys[] = $key;

        return str_starts_with($key, 'flex-fields:avatar-catalog:v1:') && $ttl === 86400;
    })->andReturnUsing(fn (string $key, int $ttl, Closure $read) => $read());

    $first = new FlexAvatarProvider('egypt');
    $second = new FlexAvatarProvider('egypt');
    expect($keys)->toBe([]);
    $page = $first->page(null, 1);
    expect($keys)->toHaveCount(1)
        ->and($second->page(null, 1)->items[0]->id)->toBe($page->items[0]->id)
        ->and($second->image($page->items[0]->id))->toBeInstanceOf(AvatarImage::class);
});

it('pages every bundled collection with bounded originals and separate previews', function (string $category, int $count): void {
    $collection = AvatarCollection::flexPack('Characters', $category);
    expect($collection->label)->toBe('Characters')->and($collection->provider)->toBeInstanceOf(FlexAvatarProvider::class);
    $cursor = null;
    $items = [];
    do {
        $page = $collection->provider->page($cursor, 12);
        $items = [...$items, ...$page->items];
        $cursor = $page->nextCursor;
    } while ($cursor !== null);
    expect($items)->toHaveCount($count)
        ->and(array_unique(array_map(fn ($item) => $item->id, $items)))->toHaveCount($count)
        ->and($collection->provider->image('../secret'))->toBeNull();
    foreach ($items as $item) {
        $image = $collection->provider->image($item->id);
        $payload = $image->selection(524288);
        $dimensions = getimagesizefromstring(base64_decode($payload['base64'], true));
        expect($payload['type'])->toBe('image/avif')
            ->and($payload['name'])->toBe($item->id.'.avif')
            ->and($dimensions[0])->toBeLessThanOrEqual(900)->and($dimensions[1])->toBeLessThanOrEqual(900)
            ->and($image->preview(524288)['url'])->toEndWith('/'.$category.'/preview-300px/'.$item->id.'.avif');
    }
    expect(fn () => $collection->provider->page('../1', 12))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $collection->provider->page(null, 100))->toThrow(InvalidArgumentException::class);
})->with([['animals', 31], ['art', 20], ['egypt', 13], ['greek', 20], ['slavic', 12]]);

it('validates gallery limits and replaces all defaults with application collections', function (): void {
    expect((new AvatarGallery([]))->toArray()['collections'])->toBe([])
        ->and((new AvatarGallery([AvatarCollection::diceBear('sprouts')]))->toArray()['collections'])->toHaveCount(1)
        ->and(array_column(AvatarGallery::defaults(includeDiceBear: false)->toArray()['collections'], 'id'))
        ->toBe(['flex-pack', 'flex-art', 'flex-greek', 'flex-slavic', 'flex-egypt'])
        ->and(fn () => AvatarCollection::flexPack(category: '../private'))->toThrow(InvalidArgumentException::class);
    foreach ([['pageSize' => 49], ['tileSize' => 0], ['imageSize' => 4096], ['maxCachedImages' => 0], ['maxItemsPerCollection' => 1], ['imageFit' => 'invalid']] as $options) {
        expect(fn () => new AvatarGallery([], ...$options))->toThrow(InvalidArgumentException::class);
    }
    expect(fn () => new AvatarPage([new AvatarOption('same', 'One'), new AvatarOption('same', 'Two')]))->toThrow(InvalidArgumentException::class);
});

it('blocks unsafe sources and bounds generated images', function (): void {
    foreach (['../private.png', '/etc/passwd', 'folder/../private.png', 'folder\\private.png'] as $path) {
        expect(fn () => AvatarImage::disk('private', $path))->toThrow(InvalidArgumentException::class);
    }
    foreach (['../9.avif', '/9.avif', '9.svg', '9/preview.avif', '9.avif?secret'] as $path) {
        expect(fn () => AvatarImage::bundled($path))->toThrow(InvalidArgumentException::class);
    }
    expect(fn () => AvatarImage::url('file:///etc/passwd'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => AvatarImage::url('https://user:secret@example.com/avatar.png'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => AvatarImage::svg('<svg><script>alert(1)</script></svg>'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => AvatarImage::svg('<svg xmlns="http://www.w3.org/2000/svg"/>')->selection(5))->toThrow(RuntimeException::class);
});
