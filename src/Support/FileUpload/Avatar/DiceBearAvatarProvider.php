<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\FileUpload\Avatar;

use Composer\InstalledVersions;
use DiceBear\Avatar;
use DiceBear\Style;
use InvalidArgumentException;
use RuntimeException;

final class DiceBearAvatarProvider implements AvatarProvider
{
    private ?Style $definition = null;

    /** @param array<string, mixed> $options */
    public function __construct(
        private readonly string $style,
        private readonly int $count = 60,
        private readonly array $options = [],
        private readonly string $seedPrefix = 'flex',
    ) {
        if (! preg_match('/^[a-z][a-z0-9-]{0,63}$/D', $style) || $count < 1 || $count > 10000 || strlen($seedPrefix) > 128 || strlen(json_encode($options, JSON_THROW_ON_ERROR)) > 16384) {
            throw new InvalidArgumentException('DiceBear collections require a valid style, bounded options and 1–10000 avatars.');
        }
    }

    public function page(?string $cursor, int $limit): AvatarPage
    {
        if ($cursor !== null && (! ctype_digit($cursor) || strlen($cursor) > 5)) {
            throw new InvalidArgumentException('Invalid DiceBear collection cursor.');
        }
        $offset = (int) ($cursor ?? 0);
        $end = min($this->count, $offset + $limit);
        $items = [];
        for ($index = $offset; $index < $end; $index++) {
            $items[] = new AvatarOption((string) $index, $this->style.' '.($index + 1));
        }

        return new AvatarPage($items, $end < $this->count ? (string) $end : null);
    }

    public function image(string $id): ?AvatarImage
    {
        if (! ctype_digit($id) || strlen($id) > 5 || (int) $id >= $this->count || (string) (int) $id !== $id) {
            return null;
        }
        if (! class_exists(Avatar::class) || ! class_exists(Style::class) || ! InstalledVersions::isInstalled('dicebear/styles')) {
            throw new RuntimeException('Install the optional dicebear/core and dicebear/styles packages to use local DiceBear avatar collections.');
        }
        if ($this->definition === null) {
            $directory = InstalledVersions::getInstallPath('dicebear/styles');
            $path = $directory.'/src/'.$this->style.'.json';
            if (! is_file($path)) {
                throw new RuntimeException('The installed DiceBear library does not contain the configured style.');
            }
            $this->definition = Style::fromJson((string) file_get_contents($path));
        }
        $avatar = new Avatar($this->definition, [...$this->options, 'seed' => $this->seedPrefix.'-'.$id]);

        return AvatarImage::svg((string) $avatar, $this->style.'-'.$id.'.svg');
    }
}
