<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\FileUpload\Avatar;

use Bjanczak\FilamentFlexFields\Support\Assets\Manifest\ArtifactPath;
use Bjanczak\FilamentFlexFields\Support\Assets\Publication\ReleaseInventory;
use Composer\InstalledVersions;
use RuntimeException;
use UseFlex\Avatars\Catalog;

/** Publishes the Composer-owned artwork as a separate immutable release. */
final class FlexAvatarAssets
{
    private const PACKAGE = 'useflex/avatars';

    public static function publicDirectory(): string
    {
        $reference = InstalledVersions::getReference(self::PACKAGE) ?? InstalledVersions::getVersion(self::PACKAGE);
        if ($reference === null || ! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9.-]{0,63}$/D', $reference)) {
            throw new RuntimeException('Cannot resolve the installed FLEX Avatars release.');
        }

        return ReleaseInventory::prefix((string) config('filament.assets_path', '')).'filament-flex-fields-assets/avatars/'.$reference;
    }

    public static function inventory(): ReleaseInventory
    {
        $catalog = new Catalog;
        $root = ArtifactPath::root(Catalog::assetsPath());
        $files = [];
        foreach ($catalog->collections() as $collection) {
            foreach ($catalog->avatars($collection['id']) as $avatar) {
                foreach ([$avatar['image'], $avatar['preview']] as $path) {
                    $source = ArtifactPath::source($root, $path);
                    $hash = hash_file('sha256', $source);
                    $size = filesize($source);
                    if ($hash === false || $size === false) {
                        throw new RuntimeException('Cannot verify the installed FLEX Avatars asset.');
                    }
                    $files[$path] = ['sha256' => $hash, 'bytes' => $size];
                }
            }
        }
        ksort($files);

        return new ReleaseInventory($root, $files, json_encode([
            'package' => self::PACKAGE,
            'files' => $files,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES).PHP_EOL);
    }
}
