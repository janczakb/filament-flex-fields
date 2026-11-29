<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\Fal;

use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaFailure;
use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\ImageEditCandidate;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Contracts\Gateway\ImageGateway;
use Laravel\Ai\Contracts\Providers\ImageProvider;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Files\Base64Image;
use Laravel\Ai\Responses\Data\GeneratedImage;
use Laravel\Ai\Responses\Data\ImageUsage;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\ImageResponse;
use Throwable;

final class FalImageGateway implements ImageGateway
{
    public static function supports(string $model): bool
    {
        return in_array($model, ['fal-ai/nano-banana-2/edit', 'fal-ai/nano-banana-pro/edit'], true);
    }

    public function generateImage(ImageProvider $provider, string $model, string $prompt, array $attachments = [],
        ?string $size = null, ?string $quality = null, ?int $timeout = null, array $providerOptions = []): ImageResponse
    {
        $key = $provider->providerCredentials()['key'] ?? null;
        $count = $providerOptions['n'] ?? 1;
        if (! self::supports($model) || ! is_string($key) || trim($key) === '' || ! is_int($count) || $count < 1 || $count > 4
            || count($attachments) < 1 || count($attachments) > 14) {
            throw new MediaFailure('image_edit_options', 'The fal image editing profile is unavailable.');
        }
        $urls = [];
        $bytes = 0;
        foreach ($attachments as $attachment) {
            // Deliberately do not fetch RemoteImage URLs or expose private storage URLs.
            if (! $attachment instanceof Base64Image || strlen($attachment->base64) > (int) ceil(ImageEditCandidate::MAX_BYTES / 3) * 4
                || ($content = base64_decode($attachment->base64, true)) === false) {
                throw new MediaFailure('image_edit_image', 'fal image editing requires bounded inline images.');
            }
            $image = new ImageEditCandidate('input.png', $content);
            $bytes += strlen($image->bytes);
            if ($bytes > 32 * 1024 * 1024) {
                throw new MediaFailure('image_edit_image', 'The combined input images exceed 32 MiB.');
            }
            $urls[] = 'data:'.$image->mime.';base64,'.$attachment->base64;
        }
        // Application-owned options may tune the model, never replace source/auth/output transport.
        $options = array_intersect_key($providerOptions, array_flip(['seed', 'safety_tolerance', 'system_prompt', 'enable_web_search']));
        $payload = [...$options, ...$provider->defaultImageOptions($size, $quality),
            'prompt' => $prompt, 'image_urls' => $urls, 'num_images' => $count,
            'output_format' => 'png', 'sync_mode' => true, 'limit_generations' => true];
        $maximumResponse = $count * ((int) ceil(ImageEditCandidate::MAX_BYTES / 3) * 4) + 65536;
        try {
            $response = Http::withToken($key, 'Key')->acceptJson()->withoutRedirecting()
                ->connectTimeout(10)->timeout($timeout ?? 120)
                ->withHeaders(['X-Fal-Store-IO' => '0', 'X-Fal-No-Retry' => '1', 'x-app-fal-disable-fallback' => 'true'])
                ->withOptions(['progress' => static function ($total, $downloaded) use ($maximumResponse): void {
                    if ($downloaded > $maximumResponse || $total > $maximumResponse) {
                        throw new AiException('The fal response exceeds the image editing byte limit.');
                    }
                }])->post('https://fal.run/'.$model, $payload);
        } catch (Throwable) {
            // Transport exceptions may contain prompts, data URIs and headers. Do not propagate them.
            throw new AiException('The fal image request did not complete. Its billing status is unknown.');
        }
        if ($response->status() === 429) {
            throw RateLimitedException::forProvider($provider->name());
        }
        if ($response->status() === 402) {
            throw InsufficientCreditsException::forProvider($provider->name());
        }
        if (! $response->successful()) {
            throw new AiException('The fal image request was rejected (HTTP '.$response->status().').');
        }
        if (strlen($response->body()) > $maximumResponse) {
            throw new AiException('The fal response exceeds the image editing byte limit.');
        }
        $images = $response->json('images');
        if (! is_array($images) || ! array_is_list($images) || $images === [] || count($images) > $count) {
            throw new AiException('The fal image response is invalid.');
        }
        $results = [];
        foreach ($images as $result) {
            $url = is_array($result) ? ($result['url'] ?? null) : null;
            if (! is_string($url) || ! str_starts_with($url, 'data:image/png;base64,')
                || strlen($url) > ((int) ceil(ImageEditCandidate::MAX_BYTES / 3) * 4) + 22
                || ($content = base64_decode(substr($url, 22), true)) === false) {
                throw new AiException('The fal image response did not contain a bounded inline PNG.');
            }
            $candidate = new ImageEditCandidate('edited.png', $content);
            if ($candidate->mime !== 'image/png') {
                throw new AiException('The fal image response has an unexpected format.');
            }
            $results[] = new GeneratedImage(base64_encode($candidate->bytes), $candidate->mime);
        }

        return new ImageResponse(collect($results), new ImageUsage, new Meta($provider->name(), $model));
    }
}
