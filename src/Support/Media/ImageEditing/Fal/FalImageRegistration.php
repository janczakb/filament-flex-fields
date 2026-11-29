<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\Fal;

use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Laravel\Ai\AiManager;

final class FalImageRegistration
{
    public static function register(Container $app): void
    {
        // A class-string callback does not resolve or require the optional SDK.
        $app->afterResolving(AiManager::class, static function (AiManager $manager): void {
            $manager->extend('flex-fal', function (Container $container, array $config): FalImageProvider {
                return new FalImageProvider($config, $container->make(Dispatcher::class));
            });
        });
    }
}
