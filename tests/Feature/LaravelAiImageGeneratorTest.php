<?php

declare(strict_types=1);

use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaFailure;
use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\ImageEditCandidate;
use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\ImageEditModel;
use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\ImageEditModels;
use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\LaravelAiImageGenerator;
use Laravel\Ai\AiServiceProvider;
use Laravel\Ai\Image;
use Laravel\Ai\Prompts\ImagePrompt;

beforeEach(function (): void {
    if (! class_exists(Image::class)) {
        $this->markTestSkipped('Optional Laravel AI SDK is not installed.');
    }
    app()->register(AiServiceProvider::class);
    config()->set('ai.providers.openai', ['driver' => 'openai', 'key' => 'test-only-not-a-real-key']);
    config()->set('ai.providers.gemini', ['driver' => 'gemini', 'key' => 'test-only-not-a-real-key']);
    $this->bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLbtAAAAABJRU5ErkJggg==');
    $this->source = new ImageEditCandidate('original.png', $this->bytes);
    Image::fake([base64_encode($this->bytes)])->preventStrayImages();
});

it('sends original and references through the real SDK API with approved quality and ratio', function (): void {
    $results = app(LaravelAiImageGenerator::class)->generate($this->source, 'Replace the glasses using image 2', ImageEditModel::openAi(), [$this->source], ['aspect' => '3:2', 'quality' => 'high', 'count' => 1]);
    expect($results)->toHaveCount(1)->and($results[0]->bytes)->toBe($this->bytes);
    Image::assertGenerated(fn (ImagePrompt $prompt) => $prompt->attachments->count() === 2 && $prompt->model === 'gpt-image-1.5' && $prompt->size === '3:2' && $prompt->quality === 'high');
});

it('leaves aspect selection to Gemini when retaining the source composition', function (): void {
    app(LaravelAiImageGenerator::class)->generate($this->source, 'Change the background', ImageEditModel::gemini(), [], ['aspect' => 'original', 'quality' => 'medium']);
    Image::assertGenerated(fn (ImagePrompt $prompt) => $prompt->provider->name() === 'gemini' && $prompt->size === null && $prompt->quality === 'medium');
});

it('rejects unsupported ratios, reference counts, batch counts and quality before any provider call', function (): void {
    foreach ([['count' => 4], ['aspect' => '15:1'], ['quality' => 'ultra']] as $options) {
        expect(fn () => app(LaravelAiImageGenerator::class)->generate($this->source, 'Edit', ImageEditModel::gemini(), [], $options))->toThrow(MediaFailure::class);
    }
    expect(fn () => app(LaravelAiImageGenerator::class)->generate($this->source, 'Edit', new ImageEditModel('none', 'No references', 'openai', 'gpt-image-1.5'), [$this->source]))->toThrow(MediaFailure::class);
    Image::assertNothingGenerated();
});

it('hides unconfigured providers and SDK adapters which cannot edit their input', function (): void {
    config()->set('ai.providers.openai.key', '');
    expect(app(ImageEditModels::class)->available(ImageEditModel::openAi()))->toBeFalse();
    foreach (['xai', 'azure-openai'] as $provider) {
        config()->set('ai.providers.'.$provider, ['driver' => $provider, 'key' => 'test-only-not-a-real-key']);
        expect(app(ImageEditModels::class)->available(new ImageEditModel($provider, $provider, $provider, 'an-image-model')))->toBeFalse();
    }
    Image::assertNothingGenerated();
});

it('localizes stock quality labels while preserving application labels and complete catalogs', function (): void {
    app()->setLocale('en');
    expect(ImageEditModel::openAi()->qualities['high'])->toBe('High');
    app()->setLocale('pl');
    expect(ImageEditModel::openAi()->qualities['high'])->toBe('Wysoka');
    $custom = new ImageEditModel('custom', 'Studio', 'gemini', 'gemini-3.1-flash-image', qualities: ['high' => 'Print']);
    expect($custom->qualities['high'])->toBe('Print');

    $root = dirname(__DIR__, 2).'/resources/lang/';
    $english = require $root.'en/ai-image-editor.php';
    foreach (['pl', 'de', 'es', 'fr', 'it', 'nl', 'pt_BR'] as $locale) {
        $messages = require $root.$locale.'/ai-image-editor.php';
        expect(array_keys($messages))->toEqualCanonicalizing(array_keys($english));
        expect($messages['reference_limit'])->toContain(':max');
    }
});
