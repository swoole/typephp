<?php

namespace Gui;

final class Button extends Widget
{
    public function __construct(string $caption, private int $step)
    {
        parent::__construct($caption);
    }

    public function click(\Counter $counter): void
    {
        $counter->change($this->step);
    }

    public function paint(): string
    {
        return '[' . $this->caption . ']';
    }
}
