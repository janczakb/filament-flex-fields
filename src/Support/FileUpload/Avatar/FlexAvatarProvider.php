<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\FileUpload\Avatar;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use UseFlex\Avatars\Catalog;

/** Optional packaged images. Pages contain IDs; only visible thumbnails are fetched. */
final class FlexAvatarProvider implements AvatarProvider
{
    public const CATEGORIES = ['animals', 'art', 'greek', 'slavic', 'egypt'];

    private const DISPLAY_ORDER = [
        'animals' => [
            'crocodile', 'chameleon', 'hyena', 'parrot', 'penguin',
            'frog', 'black-panther', 'poodle', 'ginger-cat', 'vulture',
            'bull', 'leopard', 'pig', 'shark', 'gorilla',
            'dalmatian', 'eagle', 'tiger', 'sloth', 'whale',
            'purple-cat', 'snail', 'seal', 'cow', 'walrus',
            'raccoon', 'ostrich', 'bear', 'rhinoceros', 'owl',
            'zebra',
        ],
        'art' => [
            'quiet-smile', 'celestial-orbits', 'starry-brush', 'white-fur-companion', 'citrus-mystery',
            'melting-clock', 'apple-and-gravity', 'graffiti-crown', 'emerald-gloves', 'crimson-quill',
            'flower-crown', 'glowing-vial', 'cubist-colors', 'silver-beard-sketchbook', 'chalkboard-genius',
            'pearl-gaze', 'polka-dot-muse', 'pop-can-palette', 'sea-breeze', 'waterlily-dream',
        ],
        'greek' => [
            'zeus', 'hermes', 'medusa', 'herakles', 'satyros',
            'hades', 'minotauros', 'pegasos', 'dionysos', 'athena',
            'cyclops', 'aphrodite', 'apollo', 'ares', 'artemis',
            'demeter', 'hekate', 'hephaistos', 'hera', 'poseidon',
        ],
        'slavic' => [
            'leshy', 'chort', 'baba-yaga', 'vodyanoy', 'upyr',
            'poludnitsa', 'veles', 'nochnitsa', 'svantovit', 'devana',
            'morana', 'perun',
        ],
        'egypt' => [
            'anubis', 'apep', 'bastet', 'sobek', 'horus',
            'osiris', 'serket', 'taweret', 'meretseger', 'sphinx',
            'bennu', 'thoth', 'isis',
        ],
    ];

    /** @var array<string, array{key: string, entries: array<string, array{id: string, image: string, preview: string}>}> */
    private static array $catalogs = [];

    /** @param list<string> $order */
    public function __construct(
        private readonly string $category = 'animals',
        private readonly array $order = [],
    ) {
        if (! in_array($category, self::CATEGORIES, true)) {
            throw new InvalidArgumentException('Unknown FLEX avatar collection.');
        }

        if (! array_is_list($order)) {
            throw new InvalidArgumentException('FLEX avatar order must be a list of unique avatar keys.');
        }
        $seen = [];
        foreach ($order as $id) {
            if (! is_string($id) || ! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,255}$/D', $id) || isset($seen[$id])) {
                throw new InvalidArgumentException('FLEX avatar order must be a list of unique avatar keys.');
            }
            $seen[$id] = true;
        }
    }

    /** @return array<string, array{id: string, image: string, preview: string}> */
    private function catalog(): array
    {
        $path = Catalog::assetsPath().'/'.$this->category.'/catalog.json';
        clearstatcache(true, $path);
        $file = @stat($path);
        if ($file === false) {
            throw new RuntimeException('The bundled avatar catalogue could not be opened.');
        }
        $key = 'flex-fields:avatar-catalog:v1:'.hash('sha256', implode(':', [$path, $file['ino'], $file['mtime'], $file['ctime'], $file['size']]));
        if ((self::$catalogs[$this->category]['key'] ?? null) === $key) {
            return self::$catalogs[$this->category]['entries'];
        }

        $read = function (): array {
            $entries = [];
            $prefixLength = strlen($this->category) + 1;
            foreach ((new Catalog)->avatars($this->category) as $avatar) {
                $id = substr($avatar['id'], $prefixLength);
                $entries[$id] = ['id' => $id, 'image' => $avatar['image'], 'preview' => $avatar['preview']];
            }

            return $entries;
        };
        $entries = rescue(fn () => Cache::remember($key, 86400, $read), $read, report: false);
        self::$catalogs[$this->category] = ['key' => $key, 'entries' => $entries];

        return $entries;
    }

    public function page(?string $cursor, int $limit): AvatarPage
    {
        if (($cursor !== null && (! ctype_digit($cursor) || strlen($cursor) > 5)) || $limit < 1 || $limit > 48) {
            throw new InvalidArgumentException('Invalid packaged avatar page.');
        }
        $catalog = $this->catalog();
        $first = [];
        foreach (array_merge($this->order, self::DISPLAY_ORDER[$this->category]) as $id) {
            if (isset($catalog[$id])) {
                $first[$id] = $catalog[$id];
            }
        }
        $catalog = $first + $catalog;
        $offset = (int) ($cursor ?? 0);
        $items = [];
        foreach (array_slice($catalog, $offset, $limit) as $entry) {
            $items[] = new AvatarOption($entry['id'], Str::headline($entry['id']));
        }
        $next = $offset + count($items);

        return new AvatarPage($items, $next < count($catalog) ? (string) $next : null);
    }

    public function image(string $id): ?AvatarImage
    {
        $entry = $this->catalog()[$id] ?? null;

        return $entry === null ? null : AvatarImage::bundled($entry['image'], $entry['preview']);
    }
}
