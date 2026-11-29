<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\ImageEditing;

use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaFailure;
use Laravel\Ai\Files\Image as ImageAttachment;
use Laravel\Ai\Image;

final class LaravelAiImageGenerator
{
    /** @param list<ImageEditCandidate> $references
     * @param  array<string, mixed>  $options
     * @return list<ImageEditCandidate>
     */
    public function generate(ImageEditCandidate $source, string $prompt, ImageEditModel $model, array $references = [], array $options = []): array
    {
        $settings = $this->validate($source, $prompt, $model, $references, $options);
        ['aspect' => $aspect, 'quality' => $quality, 'count' => $count] = $settings;
        $bytes = 0;
        $attachments = [];
        foreach ([$source, ...$references] as $image) {
            $bytes += strlen($image->bytes);
            if ($bytes > 32 * 1024 * 1024) {
                throw new MediaFailure('image_edit_image', 'The combined input images exceed 32 MiB.');
            }
            $attachments[] = ImageAttachment::fromBase64(base64_encode($image->bytes), $image->mime);
        }

        $pending = Image::of($prompt)->attachments($attachments)->timeout($model->timeout);
        if ($aspect !== '' && $aspect !== 'original') {
            $pending->size($aspect);
        }
        if (in_array($quality, ['low', 'medium', 'high'], true)) {
            $pending->quality($quality);
        }
        $pending->withProviderOptions([...$model->providerOptions, ...($count > 1 ? ['n' => $count] : [])]);
        $response = $pending->generate(provider: $model->provider, model: $model->model);
        if ($response->images->isEmpty() || $response->images->count() > $count) {
            throw new MediaFailure('image_edit_response', 'The provider returned an unexpected number of images.');
        }
        $results = [];
        foreach ($response->images as $index => $image) {
            if (! is_string($image->image) || strlen($image->image) > (int) ceil(ImageEditCandidate::MAX_BYTES / 3) * 4
                || ($bytes = base64_decode($image->image, true)) === false) {
                throw new MediaFailure('image_edit_response', 'The provider returned an invalid image.');
            }
            $results[] = new ImageEditCandidate(pathinfo($source->name, PATHINFO_FILENAME).'-edit-'.($index + 1).'.png', $bytes);
        }

        return $results;
    }

    /** @param list<ImageEditCandidate> $references
     * @param  array<string, mixed>  $options
     * @return array{aspect: string, quality: string, count: int}
     */
    public function validate(ImageEditCandidate $source, string $prompt, ImageEditModel $model, array $references = [], array $options = []): array
    {
        $prompt = trim($prompt);
        $aspect = $options['aspect'] ?? '';
        $quality = $options['quality'] ?? '';
        $aspect = $aspect === 'auto' ? '' : $aspect;
        $quality = $quality === 'auto' ? '' : $quality;
        $count = $options['count'] ?? $model->counts[0];
        if ($prompt === '' || strlen($prompt) > 8000 || mb_strlen($prompt) > 2000
            || ! is_string($aspect) || ! is_string($quality) || ! is_int($count)
            || ! in_array($count, $model->counts, true)
            || ($aspect !== '' && ! in_array($aspect, $model->ratios, true) && ! ($aspect === 'original' && $model->preserveAspect))
            || ($quality !== '' && ! array_key_exists($quality, $model->qualities))
            || ! array_is_list($references) || count($references) > $model->maxReferences
            || ! app(ImageEditModels::class)->available($model)) {
            throw new MediaFailure('image_edit_options', 'The selected image editing options are unavailable.');
        }
        $bytes = strlen($source->bytes);
        foreach ($references as $reference) {
            $bytes += strlen($reference->bytes);
        }
        if ($bytes > 32 * 1024 * 1024) {
            throw new MediaFailure('image_edit_image', 'The combined input images exceed 32 MiB.');
        }

        return ['aspect' => $aspect, 'quality' => $quality, 'count' => $count];
    }
}
