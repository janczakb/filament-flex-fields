<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\ImageEditing;

use Bjanczak\FilamentFlexFields\Support\Translations;
use InvalidArgumentException;

/** Server-owned capabilities: the browser can select values, never grant capabilities. */
final readonly class ImageEditModel
{
    /**
     * @param  list<string>  $ratios  Exact SDK size values supported by this model.
     * @param  array<string, string>  $qualities  SDK quality value => display label.
     * @param  list<int>  $counts  Batch counts supported by this model and gateway.
     * @param  array<string, mixed>  $providerOptions  Trusted application configuration only.
     */
    public function __construct(
        public string $id,
        public string $label,
        public string $provider,
        public string $model,
        public array $ratios = [],
        public array $qualities = [],
        public array $counts = [1],
        public int $maxReferences = 0,
        public bool $preserveAspect = false,
        public array $providerOptions = [],
        public int $timeout = 120,
    ) {
        if (! preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $id) || trim($label) === '' || strlen($label) > 120
            || trim($provider) === '' || trim($model) === '' || strlen($model) > 200
            || $maxReferences < 0 || $maxReferences > 13 || $timeout < 10 || $timeout > 300
            || $counts === [] || ! array_is_list($counts) || array_diff($counts, [1, 2, 3, 4]) !== []
            || ! array_is_list($ratios) || count($ratios) > 20
            || array_diff(array_keys($qualities), ['low', 'medium', 'high']) !== []) {
            throw new InvalidArgumentException('Invalid image editing model capabilities.');
        }
        foreach ($ratios as $ratio) {
            if (! preg_match('/^([1-9][0-9]{0,3}):([1-9][0-9]{0,3})$/D', $ratio)) {
                throw new InvalidArgumentException('Image aspect ratios must use width:height.');
            }
        }
    }

    /** Conservative OpenAI editing preset; the application chooses its available model ID. */
    public static function openAi(string $model = 'gpt-image-1.5', string $provider = 'openai', string $id = 'openai', string $label = 'OpenAI'): self
    {
        return new self($id, $label, $provider, $model, ['1:1', '3:2', '2:3'],
            ['low' => Translations::get('filament-flex-fields::ai-image-editor.quality_low'),
                'medium' => Translations::get('filament-flex-fields::ai-image-editor.quality_medium'),
                'high' => Translations::get('filament-flex-fields::ai-image-editor.quality_high')], [1, 4], 3);
    }

    /** Gemini native image models accept ratios; Imagen text-to-image models are not editing models. */
    public static function gemini(string $model = 'gemini-3.1-flash-image', string $provider = 'gemini', string $id = 'gemini', string $label = 'Gemini'): self
    {
        return new self($id, $label, $provider, $model,
            ['1:1', '2:3', '3:2', '3:4', '4:3', '4:5', '5:4', '9:16', '16:9', '21:9'],
            ['low' => '1K', 'medium' => '2K', 'high' => '4K'], [1], 3, true);
    }

    /** Google image editing through a separate fal.ai SDK connection. */
    public static function falGemini(string $model = 'fal-ai/nano-banana-2/edit', string $provider = 'fal', string $id = 'fal-gemini', string $label = 'Gemini · fal'): self
    {
        return new self($id, $label, $provider, $model,
            ['1:1', '2:3', '3:2', '3:4', '4:3', '4:5', '5:4', '9:16', '16:9', '21:9'],
            ['low' => '1K', 'medium' => '2K', 'high' => '4K'], [1, 4], 3, true);
    }

    /** @return array{label: string, ratios: list<string>, qualities: array<string, string>, counts: list<int>, maxReferences: int, preserveAspect: bool} */
    public function toArray(): array
    {
        return ['label' => $this->label, 'ratios' => $this->ratios, 'qualities' => $this->qualities,
            'counts' => $this->counts, 'maxReferences' => $this->maxReferences, 'preserveAspect' => $this->preserveAspect];
    }
}
