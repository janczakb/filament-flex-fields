<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\Uploads;

use InvalidArgumentException;

/** Server-resolved identity, not a browser-supplied authorization credential. */
final readonly class UploadScope
{
    public function __construct(public string $owner, public string $tenant, public string $field, public string $draft)
    {
        foreach ([$owner, $tenant, $field, $draft] as $value) {
            if (strlen($value) > 512 || preg_match('/[\x00-\x1f\x7f]/', $value) || preg_match('//u', $value) !== 1) {
                throw new InvalidArgumentException('Invalid upload scope.');
            }
        }
        if ($owner === '' || $field === '' || $draft === '') {
            throw new InvalidArgumentException('Upload owner, field and draft identities are required.');
        }
    }

    public function fingerprint(): string
    {
        return hash('sha256', json_encode([$this->owner, $this->tenant, $this->field, $this->draft], JSON_THROW_ON_ERROR));
    }
}
