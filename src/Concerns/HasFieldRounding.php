<?php

declare(strict_types=1);

namespace Bjanczak\FilamentFlexFields\Concerns;

use Bjanczak\FilamentFlexFields\Support\FlexFieldsConfig;
use Closure;

trait HasFieldRounding
{
    protected string|Closure|null $rounding = null;

    public function rounding(string|Closure|null $rounding): static
    {
        $this->rounding = $rounding;

        return $this;
    }

    public function getRounding(): string
    {
        return $this->resolveFieldRounding('md');
    }

    /** Defaults to the active Filament theme for token-aware surfaces. */
    public function getThemeRounding(): string
    {
        return $this->resolveFieldRounding('native');
    }

    private function resolveFieldRounding(string $fallback): string
    {
        $rounding = $this->evaluate($this->rounding);

        if (filled($rounding)) {
            return $rounding === 'default' && $fallback === 'native' ? $fallback : (string) $rounding;
        }

        $default = FlexFieldsConfig::getUiDefault('field_rounding', $fallback);

        return $default === 'default' ? $fallback : (string) $default;
    }
}
