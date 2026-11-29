<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\FileUpload\Avatar;

use Bjanczak\FilamentFlexFields\Support\FileUpload\RemoteFileFetcher;
use Bjanczak\FilamentFlexFields\Support\FileUpload\RemoteFilePayload;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use UseFlex\Avatars\Catalog;

/** Image sources stay server-side. Only visible previews or one selected file are read. */
final readonly class AvatarImage
{
    private function __construct(
        private string $kind,
        private string $source,
        public string $filename,
        private ?string $disk = null,
        private ?string $previewSource = null,
    ) {
        if ($filename === '' || $filename !== basename($filename) || strlen($filename) > 250 || preg_match('/[\x00-\x1f\x7f]/', $filename)) {
            throw new InvalidArgumentException('Avatar images require a plain filename.');
        }
    }

    public static function svg(string $svg, string $filename = 'avatar.svg'): self
    {
        if (strlen($svg) > 524288 || ! str_contains($svg, '<svg') || preg_match('/<!DOCTYPE|<!ENTITY|<script|<foreignObject|\bon\w+\s*=|(?:href|url)\s*[=(]\s*["\']?(?:https?:|\/\/)/i', $svg)) {
            throw new InvalidArgumentException('Generated avatar SVG must be bounded and self-contained.');
        }

        return new self('svg', $svg, $filename);
    }

    public static function bundled(string $filename, ?string $previewFilename = null): self
    {
        foreach (array_filter([$filename, $previewFilename], static fn ($value): bool => $value !== null) as $name) {
            if (! preg_match('~\A(?:[a-z][a-z0-9-]{0,63}/(?:900px|preview-300px)/)?[a-zA-Z0-9][a-zA-Z0-9_-]{0,99}\.avif\z~', $name)) {
                throw new InvalidArgumentException('Bundled avatars require a relative AVIF path in the avatar library.');
            }
        }

        return new self('bundled', $filename, basename($filename), previewSource: $previewFilename);
    }

    public static function disk(string $disk, string $path, ?string $previewPath = null, ?string $filename = null): self
    {
        foreach (array_filter([$path, $previewPath], static fn ($value): bool => $value !== null) as $source) {
            if ($source === '' || strlen($source) > 2048 || str_starts_with($source, '/') || preg_match('~(?:^|/)\.\.(?:/|$)|[\\\\\x00-\x1f\x7f]~', $source)) {
                throw new InvalidArgumentException('Avatar disk paths must stay within the configured disk.');
            }
        }

        return new self('disk', $path, $filename ?? basename($path), $disk, $previewPath);
    }

    public static function url(string $url, ?string $previewUrl = null, string $filename = 'avatar.png'): self
    {
        foreach (array_filter([$url, $previewUrl], static fn ($value): bool => $value !== null) as $address) {
            if (strlen($address) > 8192 || ! filter_var($address, FILTER_VALIDATE_URL) || ! in_array(parse_url($address, PHP_URL_SCHEME), ['http', 'https'], true) || parse_url($address, PHP_URL_USER) !== null || parse_url($address, PHP_URL_PASS) !== null) {
                throw new InvalidArgumentException('Avatar URLs must be HTTP(S) addresses without embedded credentials.');
            }
        }

        return new self('url', $url, $filename, previewSource: $previewUrl);
    }

    /** @return array{url: string}|array{name: string, type: string, base64: string} */
    public function preview(int $maxBytes): array
    {
        if ($this->kind === 'bundled') {
            return ['url' => asset(FlexAvatarAssets::publicDirectory().'/'.($this->previewSource ?? $this->source))];
        }
        if ($this->kind === 'url') {
            return ['url' => $this->previewSource ?? $this->source];
        }

        return $this->encode($this->payload($maxBytes, preview: true), $maxBytes);
    }

    /** @return array{name: string, type: string, base64: string} */
    public function selection(int $maxBytes): array
    {
        return $this->encode($this->payload($maxBytes), $maxBytes);
    }

    private function payload(int $maxBytes, bool $preview = false): RemoteFilePayload
    {
        if ($this->kind === 'svg') {
            return new RemoteFilePayload($this->source, 'image/svg+xml', $this->filename, strlen($this->source));
        }
        if ($this->kind === 'url') {
            return app(RemoteFileFetcher::class)->fetch($this->source, $maxBytes);
        }

        $path = $preview ? ($this->previewSource ?? $this->source) : $this->source;
        $stream = $this->kind === 'bundled'
            ? fopen(Catalog::assetsPath().'/'.$path, 'rb')
            : Storage::disk($this->disk)->readStream($path);
        if (! is_resource($stream)) {
            throw new RuntimeException('The avatar image could not be opened.');
        }
        try {
            $contents = stream_get_contents($stream, $maxBytes + 1);
            if ($contents === false || $contents === '' || strlen($contents) > $maxBytes) {
                throw new RuntimeException('The avatar image exceeds its byte budget or is empty.');
            }
        } finally {
            fclose($stream);
        }

        return new RemoteFilePayload($contents, (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents) ?: 'application/octet-stream', $this->filename, strlen($contents));
    }

    /** @return array{name: string, type: string, base64: string} */
    private function encode(RemoteFilePayload $payload, int $maxBytes): array
    {
        if ($payload->size > $maxBytes || $payload->size < 1) {
            throw new RuntimeException('The avatar image exceeds its byte budget or is empty.');
        }
        if ($this->kind !== 'svg') {
            $dimensions = @getimagesizefromstring($payload->contents);
            if (! is_array($dimensions) || ! in_array($dimensions['mime'], ['image/png', 'image/jpeg', 'image/webp', 'image/gif', 'image/avif'], true) || $dimensions[0] * $dimensions[1] > 16777216) {
                throw new RuntimeException('The avatar source must be a supported image within the pixel budget.');
            }
        }

        return ['name' => $this->filename, 'type' => $payload->mimeType, 'base64' => base64_encode($payload->contents)];
    }
}
