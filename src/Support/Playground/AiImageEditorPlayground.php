<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Support\Playground;

use Bjanczak\FilamentFlexFields\Filament\Actions\EditImageWithAiAction;
use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\ImageEditInput;
use Bjanczak\FilamentFlexFields\Support\Media\ImageEditing\ImageEditPreview;

final class AiImageEditorPlayground
{
    public static function configure(EditImageWithAiAction $action, bool $accept = false): EditImageWithAiAction
    {
        // Requires explicitly configured real models. Never substitutes generated fixtures.
        return $action;
    }

    public static function action(): EditImageWithAiAction
    {
        return self::configure(EditImageWithAiAction::make())
            ->sourceUsing(static fn (): ImageEditPreview => new ImageEditPreview('Scarlet macaw', 'https://images.pexels.com/photos/19461281/pexels-photo-19461281.jpeg?auto=compress&cs=tinysrgb&w=1600'))
            ->sourceImageUsing(static fn () => ImageEditInput::read(fopen(__DIR__.'/../../../resources/images/playground/scarlet-macaw.jpg', 'rb'), 'Scarlet macaw.jpg'));
    }
}
