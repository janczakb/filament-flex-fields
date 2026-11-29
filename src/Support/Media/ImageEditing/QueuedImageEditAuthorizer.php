<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\ImageEditing;

interface QueuedImageEditAuthorizer
{
    /** Recheck the actor and current resource using server-owned scope, outside the HTTP session.
     *
     * @param  array<string, mixed>  $scope
     */
    public function allows(array $scope): bool;
}
