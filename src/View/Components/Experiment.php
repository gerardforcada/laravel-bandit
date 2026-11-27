<?php

namespace Forcada\Bandit\View\Components;

use Forcada\Bandit\Bandit;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\View as ViewFactory;
use Illuminate\View\Component;

/**
 * Renders the slot named after the visitor's variant, or the default slot when there is none.
 */
final class Experiment extends Component
{
    public string $variant;

    public string $marker;

    public function __construct(Bandit $bandit, public string $name, public ?string $fallback = null)
    {
        $this->variant = $bandit->variant($name, $fallback);
        $this->marker = $bandit->marker($name, $this->variant);
        $bandit->impression($name);
    }

    public function render(): View
    {
        return ViewFactory::make('bandit::components.experiment');
    }
}
