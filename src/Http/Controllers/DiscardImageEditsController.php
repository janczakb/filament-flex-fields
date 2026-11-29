<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Http\Controllers;

use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\ImageEditSessionStore;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

final class DiscardImageEditsController
{
    public function __invoke(Request $request, ImageEditSessionStore $store): Response
    {
        $token = $request->input('workspace');
        abort_unless(is_string($token) && strlen($token) <= 2048, 422);
        try {
            $store->discardForSession($token);
        } catch (Throwable) {
            // Do not expose workspace existence or private storage errors.
            abort(403);
        }

        return response()->noContent();
    }
}
