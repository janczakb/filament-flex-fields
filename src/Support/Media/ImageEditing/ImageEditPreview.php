<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\ImageEditing;

use InvalidArgumentException;

/** An application-authorized display URL. Provider input is resolved separately on the server. */
final readonly class ImageEditPreview
{
    public function __construct(
        public string $name,
        public string $url,
        public ?string $token = null,
    ) {
        if (trim($name) === '' || mb_strlen($name) > 240 || strlen($url) > 4096
            || preg_match('~[\x00-\x20\x7f\\\\]~', $url) !== 0
            || parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PASS) !== null
            || (! preg_match('~^/(?!/)~', $url)
                && (! preg_match('~^https?://~i', $url) || ! filter_var($url, FILTER_VALIDATE_URL)))) {
            throw new InvalidArgumentException('An image preview requires a label and an HTTP or same-origin URL.');
        }
    }

    /** @return array{name: string, url: string, token?: string} */
    public function toArray(): array
    {
        return ['name' => $this->name, 'url' => $this->url] + ($this->token === null ? [] : ['token' => $this->token]);
    }
}
