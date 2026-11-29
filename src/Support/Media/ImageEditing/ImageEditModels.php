<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\ImageEditing;

use Laravel\Ai\AiManager;
use Throwable;

final class ImageEditModels
{
    /** SDK 1.3's Azure adapter rejects attachments; xAI's image adapter ignores them. */
    public function available(ImageEditModel $model): bool
    {
        if (! class_exists(AiManager::class)) {
            return false;
        }
        $config = config('ai.providers.'.$model->provider);
        if (! is_array($config) || ! is_string($config['key'] ?? null) || trim($config['key']) === ''
            || ! in_array($config['driver'] ?? null, ['openai', 'gemini', 'openrouter', 'flex-fal'], true)) {
            return false;
        }
        if (($config['driver'] ?? null) === 'flex-fal' && ! Fal\FalImageGateway::supports($model->model)) {
            return false;
        }
        try {
            app(AiManager::class)->imageProvider($model->provider);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /** @return list<ImageEditModel> */
    public function configured(): array
    {
        $models = config('filament-flex-fields.media_capture.ai_image_editor.models', []);
        if (! is_array($models)) {
            return [];
        }

        $profiles = [];
        foreach ($models as $model) {
            if (is_array($model)) {
                $model = new ImageEditModel(...$model);
            }
            if ($model instanceof ImageEditModel && $this->available($model)) {
                $profiles[] = $model;
            }
        }

        return $profiles;
    }
}
