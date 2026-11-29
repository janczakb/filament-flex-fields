<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\Fal;

use Illuminate\Contracts\Events\Dispatcher;
use Laravel\Ai\Contracts\Gateway\ImageGateway;
use Laravel\Ai\Contracts\Providers\ImageProvider;
use Laravel\Ai\Providers\Concerns\GeneratesImages;
use Laravel\Ai\Providers\Concerns\HasImageGateway;
use Laravel\Ai\Providers\Provider;

/** An image-only SDK extension; no Gemini credentials or text gateway are reused. */
final class FalImageProvider extends Provider implements ImageProvider
{
    use GeneratesImages;
    use HasImageGateway;

    /** @param array<string, mixed> $config */
    public function __construct(protected array $config, protected Dispatcher $events) {}

    public function imageGateway(): ImageGateway
    {
        return $this->imageGateway ??= new FalImageGateway;
    }

    public function defaultImageModel(): string
    {
        return 'fal-ai/nano-banana-2/edit';
    }

    /** @return array<string, string> */
    public function defaultImageOptions(?string $size = null, ?string $quality = null): array
    {
        return ['aspect_ratio' => $size ?? 'auto', 'resolution' => match ($quality) {
            'medium' => '2K', 'high' => '4K', default => '1K',
        }];
    }
}
