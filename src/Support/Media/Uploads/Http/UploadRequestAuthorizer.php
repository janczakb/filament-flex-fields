<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Media\Uploads\Http;

use Bjanczak\FilamentFlexFields\Support\Media\Uploads\UploadScope;
use Illuminate\Http\Request;

interface UploadRequestAuthorizer
{
    /** Resolve trusted identities from the authenticated application; null denies access. */
    public function resolve(Request $request, string $sessionId): ?UploadScope;
}
