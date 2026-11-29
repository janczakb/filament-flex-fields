<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\FileUpload\Avatar;

use Closure;

final readonly class CallbackAvatarProvider implements AvatarProvider
{
    /**
     * @param  Closure(?string, int): AvatarPage  $page
     * @param  Closure(string): ?AvatarImage  $image
     */
    public function __construct(private Closure $page, private Closure $image) {}

    public function page(?string $cursor, int $limit): AvatarPage
    {
        return ($this->page)($cursor, $limit);
    }

    public function image(string $id): ?AvatarImage
    {
        return ($this->image)($id);
    }
}
