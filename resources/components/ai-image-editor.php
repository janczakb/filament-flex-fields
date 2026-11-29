<?php

declare(strict_types=1);

use Bjanczak\FilamentFlexFields\Support\Components\ComponentDefinition;
use Bjanczak\FilamentFlexFields\Support\Components\ComponentKind;

return new ComponentDefinition(
    id: 'ai-image-editor',
    kind: ComponentKind::Display,
    styles: ['ai-image-editor'],
    entry: 'ai-image-editor',
    uses: ['flex-textarea', 'select-field'],
);
