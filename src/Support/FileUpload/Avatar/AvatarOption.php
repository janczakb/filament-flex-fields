<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\FileUpload\Avatar;

use InvalidArgumentException;

final readonly class AvatarOption
{
    public function __construct(public string $id, public string $label, public bool $disabled = false)
    {
        if ($id === '' || strlen($id) > 256 || preg_match('/[\x00-\x1f\x7f]/', $id) || $label === '' || mb_strlen($label) > 250) {
            throw new InvalidArgumentException('Avatar options require a bounded ID and label.');
        }
    }

    /** @return array{id: string, label: string, disabled: bool} */
    public function toArray(): array
    {
        return ['id' => $this->id, 'label' => $this->label, 'disabled' => $this->disabled];
    }
}
