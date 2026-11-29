<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\FileUpload\Avatar;

use Illuminate\Support\Facades\Lang;
use InvalidArgumentException;

final readonly class AvatarCollection
{
    public function __construct(
        public string $id,
        public string $label,
        public AvatarProvider $provider,
        public string $description = '',
        public ?string $attribution = null,
        public ?string $attributionUrl = null,
    ) {
        if (! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,63}$/D', $id) || $label === '' || mb_strlen($label) > 150 || mb_strlen($description) > 500 || ($attribution !== null && mb_strlen($attribution) > 500)) {
            throw new InvalidArgumentException('Avatar collections require a valid unique ID and bounded labels.');
        }
        if ($attributionUrl !== null && (! filter_var($attributionUrl, FILTER_VALIDATE_URL) || ! in_array(parse_url($attributionUrl, PHP_URL_SCHEME), ['https', 'http'], true))) {
            throw new InvalidArgumentException('Avatar attribution must use an HTTP(S) URL.');
        }
    }

    /** @param array<string, mixed> $options */
    public static function diceBear(string $style, ?string $label = null, int $count = 60, array $options = [], string $seedPrefix = 'flex'): self
    {
        return new self($style, $label ?? ucfirst($style), new DiceBearAvatarProvider($style, $count, $options, $seedPrefix),
            attribution: $style === 'dylan' ? 'Dylan by Natalia Spivak · CC BY 4.0' : 'DiceBear · '.$style,
            attributionUrl: 'https://www.dicebear.com/styles/'.$style.'/');
    }

    /** @param array<string, string|array{path: string, label?: string, preview?: string}> $files */
    public static function disk(string $id, string $label, string $disk, array $files): self
    {
        return new self($id, $label, new DiskAvatarProvider($disk, $files));
    }

    /** @param list<string> $order Avatar IDs to show first, in display order. */
    public static function flexPack(?string $label = null, string $category = 'animals', array $order = []): self
    {
        $provider = new FlexAvatarProvider($category, $order);

        return new self(
            $category === 'animals' ? 'flex-pack' : 'flex-'.$category,
            $label ?? Lang::string('filament-flex-fields::default.file_upload.avatar_gallery.flex_'.$category),
            $provider,
        );
    }

    /** @return array{id: string, label: string, description: string, attribution: ?string, attributionUrl: ?string} */
    public function toArray(): array
    {
        return ['id' => $this->id, 'label' => $this->label, 'description' => $this->description,
            'attribution' => $this->attribution, 'attributionUrl' => $this->attributionUrl];
    }
}
