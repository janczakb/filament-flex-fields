<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\FileUpload\Avatar;

/** Providers resolve membership and permissions again for every image request. */
interface AvatarProvider
{
    public function page(?string $cursor, int $limit): AvatarPage;

    public function image(string $id): ?AvatarImage;
}
