<?php

declare(strict_types=1);

use Bjanczak\FilamentFlexFields\Support\Media\Data\MediaFailure;
use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\Fal\FalImageGateway;
use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\ImageEditCandidate;
use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\ImageEditModel;
use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\ImageEditModels;
use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\LaravelAiImageGenerator;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\AiManager;
use Laravel\Ai\AiServiceProvider;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Files\Image;

beforeEach(function (): void {
    if (! class_exists(AiManager::class)) {
        $this->markTestSkipped('Optional Laravel AI SDK is not installed.');
    }
    app()->register(AiServiceProvider::class);
    config()->set('ai.providers.fal', ['driver' => 'flex-fal', 'key' => 'test-only-fal-secret']);
    config()->set('ai.providers.gemini', ['driver' => 'gemini', 'key' => 'must-never-be-used']);
    Http::preventStrayRequests();
    $this->bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLbtAAAAABJRU5ErkJggg==');
    $this->source = new ImageEditCandidate('original.png', $this->bytes);
});

it('uses the fal SDK extension with inline source and references and only the fal key', function (): void {
    Http::fake(['https://fal.run/fal-ai/nano-banana-2/edit' => Http::response([
        'images' => [['url' => 'data:image/png;base64,'.base64_encode($this->bytes)]],
    ])]);
    expect(app(ImageEditModels::class)->available(ImageEditModel::falGemini()))->toBeTrue();
    $result = app(LaravelAiImageGenerator::class)->generate($this->source, 'Change the glasses', ImageEditModel::falGemini(), [$this->source], ['quality' => 'high', 'aspect' => '3:2']);
    expect($result)->toHaveCount(1)->and($result[0]->bytes)->toBe($this->bytes);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://fal.run/fal-ai/nano-banana-2/edit'
        && $request->hasHeader('Authorization', 'Key test-only-fal-secret')
        && $request->hasHeader('X-Fal-Store-IO', '0')
        && $request['resolution'] === '4K' && $request['aspect_ratio'] === '3:2'
        && $request['num_images'] === 1 && $request['sync_mode'] === true
        && count($request['image_urls']) === 2 && str_starts_with($request['image_urls'][0], 'data:image/png;base64,'));
    Http::assertSentCount(1);
});

it('maps batched fal outputs without allowing trusted options to replace sources or transport', function (): void {
    $image = ['url' => 'data:image/png;base64,'.base64_encode($this->bytes)];
    Http::fake(['https://fal.run/*' => Http::response(['images' => [$image, $image, $image, $image]])]);
    $model = new ImageEditModel('fal-test', 'Fal', 'fal', 'fal-ai/nano-banana-pro/edit',
        counts: [4], providerOptions: ['image_urls' => ['https://private.invalid'], 'prompt' => 'Wrong', 'sync_mode' => false, 'seed' => 4]);
    expect(app(LaravelAiImageGenerator::class)->generate($this->source, 'Actual prompt', $model))->toHaveCount(4);
    Http::assertSent(fn (Request $request): bool => $request['num_images'] === 4 && $request['aspect_ratio'] === 'auto'
        && $request['prompt'] === 'Actual prompt' && $request['seed'] === 4 && $request['sync_mode'] === true
        && count($request['image_urls']) === 1 && str_starts_with($request['image_urls'][0], 'data:'));
    Http::assertSentCount(1);
});

it('rejects unexpected remote output without downloading it', function (): void {
    Http::fake(['https://fal.run/*' => Http::response(['images' => [['url' => 'http://127.0.0.1/private']]])]);
    expect(fn () => app(LaravelAiImageGenerator::class)->generate($this->source, 'Edit', ImageEditModel::falGemini()))->toThrow(AiException::class);
    Http::assertSentCount(1);
});

it('maps quota and credit failures without retries or leaking provider response details', function (): void {
    Http::fake(['https://fal.run/*' => Http::sequence()
        ->push(['detail' => 'test-only-fal-secret private prompt'], 402)
        ->push(['detail' => 'test-only-fal-secret private prompt'], 429)
        ->push(['detail' => 'test-only-fal-secret private prompt'], 401)]);
    foreach ([InsufficientCreditsException::class, RateLimitedException::class, AiException::class] as $exception) {
        try {
            app(LaravelAiImageGenerator::class)->generate($this->source, 'Edit', ImageEditModel::falGemini());
            $this->fail('The provider error was not rejected.');
        } catch (AiException $error) {
            expect($error)->toBeInstanceOf($exception)->and($error->getMessage())->not->toContain('test-only-fal-secret', 'private prompt');
        }
    }
    Http::assertSentCount(3);
});

it('rejects unknown endpoints and remote inputs before making a provider request', function (): void {
    $unknown = new ImageEditModel('unknown', 'Unknown', 'fal', '../private');
    expect(app(ImageEditModels::class)->available($unknown))->toBeFalse();
    $provider = app(AiManager::class)->imageProvider('fal');
    expect(fn () => app(FalImageGateway::class)->generateImage($provider, 'fal-ai/nano-banana-2/edit', 'Edit', [Image::fromUrl('http://127.0.0.1/private')]))->toThrow(MediaFailure::class);
    Http::assertNothingSent();
});
